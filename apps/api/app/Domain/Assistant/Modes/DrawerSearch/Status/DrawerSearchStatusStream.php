<?php

namespace App\Domain\Assistant\Modes\DrawerSearch\Status;

use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\DrawerSearch\DrawerSearchMode;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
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
 * Po `get_total` a po neprošlé větě ({@see unchecked()}) se stav už nezapisuje. Zápis stavu nesmí tah shodit, je to
 * jen průběh. Zapisuje režim (`$advance`), tady se jen rozhoduje, co je stav.
 */
final readonly class DrawerSearchStatusStream
{
    public function __construct(private TurnJournal $journal) {}

    /**
     * Komu členství mezitím skončilo, za toho se Bára ani neptá modelu.
     *
     * @param  Closure(AdvanceDrawerSearch): void  $advance  zápis k hledání za toho, kdo se ptá
     */
    public function of(AssistantTurn $turn, Closure $advance): Closure
    {
        ConversationOwner::of($turn);
        $written = '';
        $silent = $this->unchecked($turn);

        return function (Event $event) use (&$written, $silent, $turn, $advance): void {
            if ($event instanceof TextDelta) {
                $written .= $event->text;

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
     * Tah sečetl peníze, nebo mu `answer_search` neprošel: text mimo `answer_search` by obešel kontrolu
     * věty i místa `{total:n}`. Číslice se ve větě nečtou (ADR 0041), rozhoduje jen, co se v tahu stalo.
     * Neprošel jakýmkoli druhem (#1733): formální chyba (místa, adresa záznamu) se ke kontrole nedostala, takže by ji
     * závěrečný text obešel stejně jako nález. Druh rozhoduje jen o pokusech ve švu, ne o tom, jestli text smí ven.
     * Registr rozhodnutí brány se bere z kontejneru až tady: závisí na nástrojích.
     *
     * TODO(#850): až druhy dostanou míry, má predikát hlídat i přečtený záznam s částkou.
     */
    public function unchecked(AssistantTurn $turn): bool
    {
        $steps = $this->journal->steps($turn);

        return $steps->succeeded(GetTotalTool::NAME) || $steps->failedCalls(AnswerSearchTool::NAME, app(GateDecisions::class)) > 0;
    }
}
