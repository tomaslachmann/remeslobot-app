<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Link;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CarriesLink;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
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
        if (! array_any($names, fn (mixed $name): bool => is_string($name) && $this->kinds->onSide($name, tradesman: false) instanceof CarriesLink)) {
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
     * Zpráva řemeslníkovi u rozhodnutí „proveď a oznam“: u odpovědi s odkazem napřed, že zákazník nabídku bere, pak
     * `$replyNotice` („rovnou jsem odpověděla“).
     *
     * @param  array{link: MessageLinkRef, notice: string}|null  $linked  z {@see of()}
     */
    public static function notice(string $replyNotice, ?array $linked): string
    {
        return $linked === null ? $replyNotice : "{$linked['notice']} {$replyNotice}";
    }

    /**
     * Zpráva řemeslníkovi o odpovědi s odkazem, kterou jádro tahu založí po jejím předání i bez „proveď a oznam“, jako
     * u nástroje `send_quote_acceptance_link`; bez odkazu žádná.
     *
     * @param  array{link: MessageLinkRef, notice: string}|null  $linked  z {@see of()}
     */
    public static function pending(AssistantTurn $turn, ?array $linked): ?PendingNotice
    {
        return $linked === null ? null : new PendingNotice($linked['notice'], null, $turn->lastInputId);
    }
}
