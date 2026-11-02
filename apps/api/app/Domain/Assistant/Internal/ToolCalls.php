<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\TurnKey;

/**
 * Volání nástrojů jedné odpovědi modelu (návrh §1.3, H3): každé projde bránou, rozhodnutí se
 * uloží jako krok dřív, než se podle něj jedná, a provede ho modul rozhodnutí s klíčem
 * `turn:{turn_id}:{krok}:{index}`. Po obnově se rozhodnutí bere z kroku (brána znovu
 * nerozhoduje) a volání se provede znovu se stejným klíčem: čtecí nástroj čte aktuální stav,
 * zápisový dostane uložený výsledek z `Actions::run`. Chybějící krok `tool_result` se doplní.
 */
final readonly class ToolCalls
{
    public function __construct(
        private ToolGate $gate,
        private GateDecisions $decisions,
        private TurnJournal $journal,
    ) {}

    /**
     * @param  list<ToolCall>  $calls  volání odpovědi uložené jako krok `$replySeq`, v jejím pořadí
     * @return list<ToolResult>
     */
    public function run(AssistantTurn $turn, int $replySeq, array $calls, TurnSteps $steps): array
    {
        $results = [];

        foreach ($calls as $index => $call) {
            $results[] = $this->one($turn, $replySeq, $index, $call, $steps);
        }

        return $results;
    }

    private function one(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, TurnSteps $steps): ToolResult
    {
        $verdict = $steps->verdict($replySeq, $index);

        if ($verdict === null) {
            $verdict = $this->gate->decide($call, $turn);
            $this->journal->recordVerdict($turn, $replySeq, $index, $call, $verdict);
        }

        $started = hrtime(true);
        $outcome = $this->decisions->get($verdict->decision)
            ->apply($call, new ToolRun($turn, TurnKey::call($turn->id, $replySeq, $index)), $verdict);

        if (! $steps->hasResult($replySeq, $index)) {
            $this->journal->recordResult($turn, $replySeq, $index, $call, $outcome, (int) round((hrtime(true) - $started) / 1_000_000));
        }

        return new ToolResult($call->id, $outcome->text, $outcome->isError);
    }
}
