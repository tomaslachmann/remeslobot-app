<?php

namespace App\Domain\Assistant\InitiatedMessage;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Předání zprávy, kterou Bára zákazníkovi zahajuje sama, odchozím zprávám (ADR 0044, #1997): šablona z kódu s tvrzeními,
 * která ověřil nástroj (`send_customer_template`, #227), nebo vlastní text, který prošel kontrolou tvrzení
 * (`write_customer`, #1281). Místnost i původ dostane výslovně od volajícího režimu (Hlídač bere místnost ze složky subjektu,
 * `WatcherDelivery`, řemeslník z výsledku volání); tady se o nich nerozhoduje. Zakázku, o které zpráva mluví, dodá nástroj ({@see ToolHandover::$jobId}, #137).
 *
 * Zprávu, kterou parťák zahajuje sám (Hlídač), nese původ `assistant`: odchozí zprávy ji drží stropem 3 zahájených zpráv
 * denně, tichými hodinami, zdí a zákazem kontaktu. Zpráva na výslovný pokyn řemeslníka nese původ `tradesman` a odejde hned
 * (#1997, zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“). Oznámení AI přidají odchozí zprávy oběma
 * (#36). Obojí ověřil nástroj a jde mimo bránu se stropem verdiktu nastaveným výslovně ({@see VerdictCeiling::explicit()}), stejně jako v režimu zákazník. Klíč šablony je
 * odvozený z klíče volání ({@see TurnKey::template()}, s ID termínu, když ho nabídka určí: `ToolOutcome::$handover->template->key`),
 * klíč vlastního textu je klíč volání; po pádu tahu se nic neposílá podruhé. Zpráva jde jako zahajovaná (`initiated()`):
 * do místnosti v režimu „mluvím jen já“ neodejde, ani když ho řemeslník zapne až po zařazení, a není odpovědí tahu
 * v rozhovoru. Zákazníkovi, který ještě nenapsal, jde jako první zpráva na jeho zapsaný kontakt
 * ({@see PersonContact::firstChannel()}, #1936, zakladatel 11. 12. 2026: „Ano, stejná pravidla jako vždy (Doporučeno)“)
 * se všemi pravidly výše. Vlastní text, u kterého Bára vybrala kanál (`write_customer` s `channel`, třeba znovu zpráva, která
 * nedošla, #1592), jde tím kanálem, jen když jím jde teď doručit (`reachableOnly`), jinak se všemi pravidly výše stejně.
 */
final readonly class InitiatedDelivery
{
    public const string NOT_SENT = 'Zpráva zákazníkovi neodešla: %s Ozvi se řemeslníkovi, nebo mlč.';

    public function __construct(private CustomerOutbox $outbox, private MessageTemplates $templates, private PersonContact $contact) {}

    /**
     * Pošle šablonu nebo vlastní text z výsledku `$outcome` do místnosti `$room` s původem `$origin`; výsledek bez nich
     * vrátí beze změny.
     * Odmítnutí odchozími zprávami je chyba volání s textem `$notSent` (`%s` je jejich důvod): zpráva pod klíčem nevznikne
     * a model se může ozvat řemeslníkovi. Zprávu z vlastní iniciativy pustila dohoda, ledaže volající v `$released` řekne, že
     * člen: bez dohody ji fronta nepustí. Text dodá volající podle toho, s kým Bára v tahu mluví.
     */
    public function handOver(Actor $actor, AssistantTurn $turn, string $room, string $callKey, ToolOutcome $outcome, InitiatedBy $origin = InitiatedBy::Assistant, string $notSent = self::NOT_SENT, Consent $released = Consent::Agreement): ToolOutcome
    {
        $reply = $outcome->handover->reply;
        $template = $outcome->handover->template;
        if ($reply === null && $template === null) {
            return $outcome;
        }
        [$content, $key] = $reply !== null
            ? [$reply->initiated(), $callKey]
            : [$this->templates->renderWith($template->name, $template->link, ...$template->claims)->initiated(), $template->key ?? TurnKey::template($callKey)];
        // Zpráva kontaktní osobě odpovídá na její vstup: příjemce i kanál určí on, ne člověk místnosti (#137).
        $replyTo = $reply?->replyTo;
        $via = $reply->via ?? ($replyTo !== null ? null : CompanyContext::run($turn->companyId, fn (): ?string => $this->contact->firstChannel($room)));
        $result = $this->outbox->send($actor->under(VerdictCeiling::explicit()), $room, $content, $origin, $this->consent($origin, $template?->name, $released), $key, $replyTo, $via, reachableOnly: $via !== null, jobId: $outcome->handover->jobId, jobConfirmed: $outcome->handover->jobConfirmed);

        if ($result->ok()) {
            return $outcome;
        }
        Log::warning('Odchozí zprávy odmítly zprávu, kterou Bára zahajuje.', ['turn_id' => $turn->id, 'template' => $template?->name, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);

        return ToolOutcome::error(sprintf($notSent, (string) $result->reason));
    }

    /** Zpráva na pokyn nese souhlas člena. Šablonu bez oblasti brána neposuzuje, tu nepustil nikdo; jinak platí `$released`. */
    private function consent(InitiatedBy $origin, ?string $template, Consent $released): ?Consent
    {
        if ($origin !== InitiatedBy::Assistant) {
            return Consent::Member;
        }

        return $template !== null && $this->templates->get($template)->area() === null ? null : $released;
    }
}
