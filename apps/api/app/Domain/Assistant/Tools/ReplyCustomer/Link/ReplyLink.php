<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Link;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CarriesLink;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Proposals\Informing\About;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Support\Tenancy\CompanyContext;

/**
 * Odkaz v odpovědi `reply_customer` (#1965): tvrzení se schopností {@see CarriesLink} (odkaz na přijetí nabídky) dá za
 * `{claim:n}` zástupné místo odkazu a tady se najde odkaz, který odpověď (i karta s ní) ponese, a co se o ní řekne
 * řemeslníkovi. Odpověď, jejíž text nemá zástupné místo odkazu právě jednou a s odkazem (odkaz už poslat nejde, dvě
 * tvrzení s odkazem, místo dvakrát, zástupné místo napsané modelem), odchozí zprávy nepřijmou
 * ({@see MessageLinks::checked()}). Podle druhu tvrzení se nevětví.
 *
 * Bere se z kontejneru až při volání jako `ReplyDraft`.
 */
final readonly class ReplyLink
{
    public function __construct(private ClaimKinds $kinds, private ReplyClaims $claims) {}

    /**
     * Odkaz a zpráva řemeslníkovi pro odpověď z volání `$call`; `null`, když odpověď tvrzení s odkazem nemá, má jich víc,
     * nebo odkaz poslat nejde. Bez tvrzení s odkazem scénář nečte.
     *
     * @return array{link: MessageLinkRef, notice: string}|null
     */
    public function of(ToolCall $call, AssistantTurn $turn): ?array
    {
        $names = array_column(ReplyClaims::claims($call), 'kind');
        if (! array_any($names, fn (mixed $name): bool => is_string($name) && $this->kinds->find($name) instanceof CarriesLink)) {
            return null;
        }
        [$script, $resolved] = $this->claims->of($call, $turn);
        $linking = array_values(array_filter($resolved, fn (array $item): bool => $item['kind'] instanceof CarriesLink));
        [$kind, $claim] = count($linking) === 1 ? [$linking[0]['kind'], $linking[0]['claim']] : [null, []];

        return ! $kind instanceof CarriesLink ? null : CompanyContext::run($turn->companyId, function () use ($kind, $claim, $script): ?array {
            $link = $kind->link($claim, $script);

            return $link === null ? null : ['link' => $link, 'notice' => $kind->notice($claim, $script)];
        });
    }

    /**
     * Odkaz do obsahu karty s odpovědí (#630), aby ho nesla i schválená odpověď (`ApprovedReply`); bez odkazu nic.
     * Odkaz je ten, který řemeslník na kartě schvaluje; schválení ověří tvrzení znovu.
     *
     * @return array{link?: array{kind: string, ref: string}}
     */
    public function card(ToolCall $call, AssistantTurn $turn): array
    {
        $linked = $this->of($call, $turn);

        return $linked === null ? [] : ['link' => ['kind' => $linked['link']->kind, 'ref' => $linked['link']->ref]];
    }

    /**
     * Argumenty výsledku odeslané odpovědi (i obnovené) kromě textu a odpovědi: u rozhodnutí „proveď a oznam“ zpráva
     * řemeslníkovi napřed o odkazu, pak `$replyNotice` („rovnou jsem odpověděla“); jinak ji o odpovědi s odkazem jádro
     * tahu založí po předání (`pendingNotice`) jako u nástroje `send_quote_acceptance_link`. Bez odkazu jen `$replyNotice`.
     *
     * @param  array{link: MessageLinkRef, notice: string}|null  $linked  z {@see of()}
     * @return array{notice: ToolNotice, endsTurn: true, pendingNotice: PendingNotice|null}
     */
    public static function sent(AssistantTurn $turn, ?array $linked, string $replyNotice): array
    {
        return [
            'notice' => new ToolNotice($linked === null ? $replyNotice : "{$linked['notice']} {$replyNotice}", afterHandOver: true),
            'endsTurn' => true,
            'pendingNotice' => $linked === null ? null : new PendingNotice($linked['notice'], null, About::noArea(), $turn->lastInputId),
        ];
    }
}
