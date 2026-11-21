<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnStop;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use Illuminate\Support\Facades\Log;

/**
 * Co Hlídač předá zákazníkovi z výsledku volání ({@see WatcherMode::handOver()}, #227): šablonu z kódu s tvrzeními,
 * která ověřil nástroj ({@see SendCustomerTemplateTool}), zatím (do #1281) nikdy text modelu (ADR 0044). Zprávu parťák
 * zahajuje sám, proto jde s původem `assistant`: odchozí zprávy ji drží stropem 3 zahájených zpráv denně, tichými
 * hodinami, zdí a zákazem kontaktu a přidají oznámení AI (#36). Text je z kódu a jde mimo bránu se stropem verdiktu
 * nastaveným výslovně ({@see VerdictCeiling::explicit()}), stejně jako šablona v režimu zákazník. Klíč zprávy je
 * odvozený z klíče volání ({@see TurnKey::template()}, s ID termínu, když ho nabídka určí: {@see
 * ToolOutcome::$templateKey}), po pádu tahu se nic neposílá podruhé. Zpráva jde jako zahajovaná (vykreslená šablona
 * `initiated()`): do místnosti v režimu „mluvím jen já“ neodejde, ani když ho řemeslník zapne až po zařazení.
 */
final readonly class WatcherDelivery
{
    public const string NOT_SENT = 'Zpráva zákazníkovi neodešla: %s Ozvi se řemeslníkovi, nebo mlč.';

    public const string STOPPED = 'Mezitím se to změnilo, zpráva zákazníkovi neodešla.';

    public function __construct(private CustomerOutbox $outbox, private MessageTemplates $templates, private SendCustomerTemplateTool $tool) {}

    /**
     * Pošle šablonu z výsledku `$outcome`; výsledek bez šablony vrátí beze změny. Tah, který přestal platit, nic
     * nepošle. Odmítnutí odchozími zprávami je chyba volání: zpráva pod klíčem nevznikne a model se může ozvat
     * řemeslníkovi.
     */
    public function handOver(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->template === null) {
            return $outcome;
        }
        $room = $this->tool->room($turn);
        if ($room === null || app(TurnStop::class)->applies($turn)) {
            return ToolOutcome::endingError(self::STOPPED);
        }
        $rendered = $this->templates->render($outcome->template, ...$outcome->templateClaims)->initiated();
        $key = $outcome->templateKey ?? TurnKey::template($callKey);
        $result = $this->outbox->send($actor->under(VerdictCeiling::explicit()), $room, $rendered, InitiatedBy::Assistant, $key);

        if ($result->ok()) {
            return $outcome;
        }
        Log::warning('Odchozí zprávy odmítly šablonu z myšlení.', ['turn_id' => $turn->id, 'template' => $outcome->template, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);

        return ToolOutcome::error(sprintf(self::NOT_SENT, (string) $result->reason));
    }

    /** Předal tah zákazníkovi zprávu? Rozhoduje, co odchozí zprávy přijaly, ne výsledek volání. */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->tool->sent($turn);
    }
}
