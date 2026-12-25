<?php

namespace App\Domain\Assistant\Modes\DrawerSearch\Status;

use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Restarted;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Reads\MeasuredReads;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\DrawerSearch\DrawerSearchMode;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchFollowUp;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stav hledání v šuplíku z průběhu tahu ({@see DrawerSearchMode::stream()}, #896): z průběhu jde řemeslníkovi jen
 * stav, co Bára napsala, než sáhla po nástroji na hledání. Co napíše před odpovědí (`answer_search`), stav není:
 * nehledá už, skládá větu, a co si k tomu poznamená, je její pracovní poznámka, ne zpráva pro řemeslníka (#937).
 * Odpověď se nestreamuje, přijde celá. Prázdný text jako stav nezapíše; v obou případech zůstane stav předchozí.
 * Po `get_total`, po přečtení záznamu s penězi a po neprošlé větě ({@see unchecked()}) se stav už nezapisuje, u navazujícího hledání
 * ({@see followsUp()}, #1734) vůbec: mohl by nést dřívější číslo z historie bez kontroly. Zápis stavu nesmí tah shodit, je to
 * jen průběh. Zapisuje režim (`$advance`), tady se jen rozhoduje, co je stav.
 */
final readonly class DrawerSearchStatusStream
{
    public function __construct(private DrawerSearchFollowUp $followUp, private MeasuredReads $measuredReads) {}

    /**
     * Komu členství mezitím skončilo, za toho se Bára ani neptá modelu.
     *
     * @param  Closure(AdvanceDrawerSearch): void  $advance  zápis k hledání za toho, kdo se ptá
     */
    public function of(AssistantTurn $turn, Closure $advance): Closure
    {
        ConversationOwner::of($turn);
        $written = '';
        // Obnova závisí na nástrojích, které přes registr režimů potřebují tento proud.
        $restored = app(TurnRestore::class)->turn($turn);
        $silent = $this->unchecked($restored) || $this->followsUp($restored);

        return function (Event $event) use (&$written, $silent, $turn, $advance): void {
            if ($event instanceof TextDelta) {
                $written .= $event->text;

                return;
            }
            if ($event instanceof Restarted) {
                $written = '';

                return;
            }
            if (! $event instanceof ToolCallStart) {
                return;
            }
            $status = trim($written);
            $written = '';

            if ($silent || $event->name === AnswerSearchTool::NAME || $status === '') {
                return;
            }

            try {
                $advance(AdvanceDrawerSearch::status($turn->lastInput(), $turn->id, $status));
            } catch (Throwable $e) {
                Log::warning('Stav hledání v šuplíku se nezapsal.', ['turn_id' => $turn->id, 'exception' => $e]);
            }
        };
    }

    /**
     * Tah sečetl peníze, přečetl záznam s penězi ({@see MeasuredReads}, #850: fakturu, jejíž částku může zopakovat), nebo
     * mu `answer_search` neprošel: text mimo `answer_search` by obešel kontrolu věty i místa `{total:n}`. Číslice se ve větě nečtou (ADR 0041), rozhoduje jen, co se v tahu stalo.
     * Neprošel jakýmkoli druhem (#1733): formální chyba (místa, adresa záznamu) se ke kontrole nedostala, takže by ji
     * závěrečný text obešel stejně jako nález. Druh rozhoduje jen o pokusech ve švu, ne o tom, jestli text smí ven.
     * Registr rozhodnutí brány se bere z kontejneru až tady: závisí na nástrojích.
     */
    public function unchecked(RestoredTurn $restored): bool
    {
        $steps = $restored->steps();

        return $steps->succeeded(GetTotalTool::NAME) || $steps->failedCalls(AnswerSearchTool::NAME, app(GateDecisions::class)) > 0 || $this->measuredReads->in($restored);
    }

    /** Navazuje hledání na dřívější odpověď ve vlákně? Pravidlo je jedno pro režim i kanál věty ({@see DrawerSearchFollowUp}). */
    public function followsUp(RestoredTurn $restored): bool
    {
        return $this->followUp->of($restored);
    }
}
