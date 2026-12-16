<?php

namespace App\Domain\Assistant\Outgoing\Initiated;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Předání zprávy, kterou Bára zákazníkovi zahajuje sama, odchozím zprávám (ADR 0044, #1997): šablona z kódu s tvrzeními,
 * která ověřil nástroj ({@see SendCustomerTemplateTool}, #227), nebo vlastní text, který prošel kontrolou tvrzení
 * ({@see WriteCustomerTool}, #1281). Místnost dostane výslovně od volajícího režimu (Hlídač ji bere ze složky subjektu,
 * `WatcherDelivery`); tady se o ní nerozhoduje.
 *
 * Zprávu parťák zahajuje sám, proto jde s původem `assistant`: odchozí zprávy ji drží stropem 3 zahájených zpráv denně,
 * tichými hodinami, zdí a zákazem kontaktu a přidají oznámení AI (#36). Obojí ověřil nástroj a jde mimo bránu se stropem
 * verdiktu nastaveným výslovně ({@see VerdictCeiling::explicit()}), stejně jako v režimu zákazník. Klíč šablony je
 * odvozený z klíče volání ({@see TurnKey::template()}, s ID termínu, když ho nabídka určí: {@see ToolOutcome::$templateKey}),
 * klíč vlastního textu je klíč volání; po pádu tahu se nic neposílá podruhé. Zpráva jde jako zahajovaná (`initiated()`):
 * do místnosti v režimu „mluvím jen já“ neodejde, ani když ho řemeslník zapne až po zařazení, a není odpovědí tahu
 * v rozhovoru. Zákazníkovi, který ještě nenapsal, jde jako první zpráva na jeho zapsaný kontakt
 * ({@see PersonContact::firstChannel()}, #1936, zakladatel 11. 12. 2026: „Ano, stejná pravidla jako vždy (Doporučeno)“)
 * se všemi pravidly výše.
 */
final readonly class InitiatedDelivery
{
    public const string NOT_SENT = 'Zpráva zákazníkovi neodešla: %s Ozvi se řemeslníkovi, nebo mlč.';

    public function __construct(private CustomerOutbox $outbox, private MessageTemplates $templates, private PersonContact $contact) {}

    /**
     * Pošle šablonu nebo vlastní text z výsledku `$outcome` do místnosti `$room`; výsledek bez nich vrátí beze změny.
     * Odmítnutí odchozími zprávami je chyba volání: zpráva pod klíčem nevznikne a model se může ozvat řemeslníkovi.
     */
    public function handOver(Actor $actor, AssistantTurn $turn, string $room, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $reply = $outcome->reply;
        if ($outcome->template === null && $reply === null) {
            return $outcome;
        }
        [$content, $key] = $reply !== null
            ? [$reply->initiated(), $callKey]
            : [$this->templates->render((string) $outcome->template, ...$outcome->templateClaims)->initiated(), $outcome->templateKey ?? TurnKey::template($callKey)];
        $first = CompanyContext::run($turn->companyId, fn (): ?string => $this->contact->firstChannel($room));
        $result = $this->outbox->send($actor->under(VerdictCeiling::explicit()), $room, $content, InitiatedBy::Assistant, $key, via: $first, reachableOnly: $first !== null);

        if ($result->ok()) {
            return $outcome;
        }
        Log::warning('Odchozí zprávy odmítly zprávu z myšlení.', ['turn_id' => $turn->id, 'template' => $outcome->template, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);

        return ToolOutcome::error(sprintf(self::NOT_SENT, (string) $result->reason));
    }
}
