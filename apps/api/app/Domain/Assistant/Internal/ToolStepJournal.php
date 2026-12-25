<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\References\TurnReferences;
use App\Domain\Assistant\RepeatedCalls\Fingerprint;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Support\Database\Jsonb;

/**
 * Zápis kroků volání nástrojů do deníku tahu: rozhodnutí brány dřív, než se podle něj jedná, a výsledek volání
 * (jen odkazy a otisky, žádné kopie vstupů a výstupů, návrh §6.3). Kroky připisuje {@see TurnJournal::append()}.
 *
 * @phpstan-import-type Recall from TouchedMemories
 */
final readonly class ToolStepJournal
{
    public function __construct(private TurnJournal $journal, private TurnReferences $references) {}

    public function recordVerdict(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, GateVerdict $verdict): void
    {
        $this->journal->append($turn, TurnStepKind::GateDecision, [
            ...$this->call($replySeq, $index, $call),
            'gate_decision' => $verdict->decision,
            'gate_reason' => $verdict->reason,
            'ceiling' => $verdict->ceiling->limit->value,
            'ceiling_person_id' => $verdict->ceiling->personId,
            'ceiling_granted' => $verdict->ceiling->granted,
        ]);
    }

    /**
     * @param  Recall|null  $recalled  co se Báře u výsledku vybavilo, jen odkazy ({@see TouchedMemories})
     * @param  string|null  $resultHash  otisk výsledku volání, které se provedlo ({@see Fingerprint::result()}); odmítnuté ho nemá
     * @param  list<string>  $recordIds  záznamy, kterých se výsledek týká (`SnapshotVersions::about()`), pro stopu kroku
     */
    public function recordResult(AssistantTurn $turn, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome, int $latencyMs, ?array $recalled = null, ?string $resultHash = null, array $recordIds = []): void
    {
        $presented = array_values(array_filter([$outcome->cards->waitingId, ...$outcome->cards->presentedIds]));
        $touched = $this->references->of($call, $outcome, $recordIds);
        $this->journal->append($turn, TurnStepKind::ToolResult, [
            ...$this->call($replySeq, $index, $call),
            'action_invocation_id' => $outcome->actionInvocationId,
            'proposal_id' => $outcome->proposalId,
            // Čekající karty, o kterých výsledek s řemeslníkem mluví: založená, tatáž už čekala, odmítnutí nad ní, žádost o její podpis.
            'presented_proposal_ids' => $presented === [] ? null : $presented,
            'pending_question' => $outcome->cards->pendingQuestion,
            'reached_tradesman' => $outcome->reachedTradesman,
            'recalled' => $recalled,
            // Text ne, jen ID: zůstanou s kostrou kroku a výmaz člověka podle nich najde tah (#1569).
            'record_ids' => $touched === null ? null : Jsonb::encode($touched),
            'is_error' => $outcome->isError,
            'failure' => $outcome->failure?->value,
            'latency_ms' => $latencyMs,
            'result_hash' => $resultHash,
        ]);
    }

    /**
     * @return array{reply_seq: int, tool_index: int, tool_name: string, tool_call_id: string, input_hash: string}
     */
    private function call(int $replySeq, int $index, ToolCall $call): array
    {
        return ['reply_seq' => $replySeq, 'tool_index' => $index, 'tool_name' => $call->name, 'tool_call_id' => $call->id, 'input_hash' => Fingerprint::input($call)];
    }
}
