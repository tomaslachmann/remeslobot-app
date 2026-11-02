<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\Gate\GateVerdict;

/**
 * Uložené kroky tahu, ze kterých obnovený tah pokračuje (návrh §1.3, H3): poslední odpověď
 * modelu, rozhodnutí brány a které nástroje už mají výsledek.
 */
final readonly class TurnSteps
{
    /**
     * @param  list<TurnStepRecord>  $steps  v pořadí `seq`
     */
    public function __construct(private array $steps) {}

    /** Poslední uložená odpověď modelu, nebo `null`, když tah model ještě nevolal. */
    public function lastReply(): ?TurnStepRecord
    {
        $replies = $this->of(TurnStepKind::ModelReply);

        return $replies === [] ? null : $replies[array_key_last($replies)];
    }

    /** Uložené rozhodnutí brány o volání `$index` odpovědi `$replySeq`. */
    public function verdict(int $replySeq, int $index): ?GateVerdict
    {
        $step = $this->call(TurnStepKind::GateDecision, $replySeq, $index);

        return $step === null ? null : new GateVerdict((string) $step->gate_decision, $step->gate_reason);
    }

    public function hasResult(int $replySeq, int $index): bool
    {
        return $this->call(TurnStepKind::ToolResult, $replySeq, $index) !== null;
    }

    /** Kolik volání nástrojů tah už měl (každé má právě jedno rozhodnutí brány). */
    public function toolCalls(): int
    {
        return count($this->of(TurnStepKind::GateDecision));
    }

    /** Má tah už krok s tímto návrhem? */
    public function hasProposal(string $proposalId): bool
    {
        return array_filter($this->of(TurnStepKind::Proposal), fn (TurnStepRecord $step) => $step->proposal_id === $proposalId) !== [];
    }

    private function call(TurnStepKind $kind, int $replySeq, int $index): ?TurnStepRecord
    {
        foreach ($this->of($kind) as $step) {
            if ($step->reply_seq === $replySeq && $step->tool_index === $index) {
                return $step;
            }
        }

        return null;
    }

    /**
     * @return list<TurnStepRecord>
     */
    private function of(TurnStepKind $kind): array
    {
        return array_values(array_filter($this->steps, fn (TurnStepRecord $step) => $step->kind === $kind));
    }
}
