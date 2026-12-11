<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnStop;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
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
 * Co Hlídač předá zákazníkovi z výsledku volání ({@see WatcherMode::handOver()}, ADR 0044): šablonu z kódu s tvrzeními,
 * která ověřil nástroj ({@see SendCustomerTemplateTool}, #227), nebo vlastní text, který prošel kontrolou tvrzení
 * ({@see WriteCustomerTool}, #1281). Zprávu parťák zahajuje sám, proto jde s původem `assistant`: odchozí zprávy ji drží
 * stropem 3 zahájených zpráv denně, tichými hodinami, zdí a zákazem kontaktu a přidají oznámení AI (#36). Obojí ověřil
 * nástroj a jde mimo bránu se stropem verdiktu nastaveným výslovně ({@see VerdictCeiling::explicit()}), stejně jako
 * v režimu zákazník. Klíč šablony je odvozený z klíče volání ({@see TurnKey::template()}, s ID termínu, když ho nabídka
 * určí: {@see ToolOutcome::$templateKey}), klíč vlastního textu je klíč volání; po pádu tahu se nic neposílá podruhé.
 * Zpráva jde jako zahajovaná (`initiated()`): do místnosti v režimu „mluvím jen já“ neodejde, ani když ho řemeslník
 * zapne až po zařazení, a není odpovědí tahu v rozhovoru. Zákazníkovi, který ještě nenapsal, jde jako první zpráva na jeho
 * zapsaný kontakt ({@see PersonContact::firstChannel()}, #1936, zakladatel 11. 12. 2026: „Je to pořád Bára: co smí poslat
 * sama podle dohod nebo přes kartu, pošle i na zapsaný kontakt.“) se všemi pravidly výše.
 *
 * TODO(#1281): místnost vlastního textu se tu čte přes `SendCustomerTemplateTool::room()`, nástroj ji pro kontrolu čte
 * z téhož ohniska zvlášť; jedno místo v neutrálním modulu zahajované zprávy (review #1348 L3).
 */
final readonly class WatcherDelivery
{
    public const string NOT_SENT = 'Zpráva zákazníkovi neodešla: %s Ozvi se řemeslníkovi, nebo mlč.';

    public const string STOPPED = 'Mezitím se to změnilo, zpráva zákazníkovi neodešla.';

    public function __construct(private CustomerOutbox $outbox, private MessageTemplates $templates, private SendCustomerTemplateTool $tool, private TemplateGuards $guards, private PersonContact $contact) {}

    /**
     * Pošle šablonu nebo vlastní text z výsledku `$outcome`; výsledek bez nich vrátí beze změny. Tah, který přestal
     * platit, nic nepošle. Odmítnutí odchozími zprávami je chyba volání: zpráva pod klíčem nevznikne a model se může ozvat
     * řemeslníkovi.
     */
    public function handOver(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $reply = $outcome->reply;
        if ($outcome->template === null && $reply === null) {
            return $outcome;
        }
        $room = $this->tool->room($turn);
        if ($room === null || app(TurnStop::class)->applies($turn)) {
            return ToolOutcome::endingError(self::STOPPED);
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

    /** Předal tah zákazníkovi zprávu? Rozhoduje, co odchozí zprávy přijaly, ne výsledek volání. */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->guards->sent($turn);
    }
}
