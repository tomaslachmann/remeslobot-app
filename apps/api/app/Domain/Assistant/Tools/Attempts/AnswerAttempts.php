<?php

namespace App\Domain\Assistant\Tools\Attempts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na odpověď nástrojem (#854, #845). Nástroj na odpověď režimu se do stropu volání
 * nepočítá ({@see TurnMode::answerTool()}), proto si neúspěšná podání hlídá sám, a to tímhle
 * počítadlem: počítá provedená volání nástroje, která v tahu skončila chybou, z kroků tahu.
 * Dokud pokus zbývá, dostane Bára návod; s posledním tah končí.
 */
final readonly class AnswerAttempts
{
    /**
     * @param  string  $tool  jméno nástroje, jehož volání se počítají
     * @param  int  $limit  kolik neúspěšných volání tah unese; tím posledním končí
     * @param  string  $exhausted  co Bára dostane, když pokusy došly
     */
    public function __construct(
        private TurnJournal $journal,
        private GateDecisions $decisions,
        private string $tool,
        private int $limit,
        private string $exhausted,
    ) {}

    /** Došly pokusy? Pak volání nemá cenu ani zkoušet. */
    public function exhausted(AssistantTurn $turn): bool
    {
        return $this->failedCalls($turn) >= $this->limit;
    }

    /**
     * Volání právě neprošlo: s dalším pokusem dostane Bára `$retry`. Bez něj tah končí a výsledek
     * nese jen `$reason`, bez výzvy, kterou by už nikdo neplnil. `$limit` je přísnější strop
     * pro tenhle druh neúspěchu.
     */
    public function failed(AssistantTurn $turn, string $retry, ?string $reason = null, ?int $limit = null): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= ($limit ?? $this->limit)
            ? ToolOutcome::endingError(trim($this->exhausted.' '.$reason))
            : ToolOutcome::error($retry);
    }

    /**
     * Obnovený tah přehrává volání, které neúspěšný výsledek už má: mezi neúspěchy tahu je
     * započítané, druhý pokus nespotřebuje.
     */
    public function replayed(AssistantTurn $turn, string $retry, ?int $limit = null): ToolOutcome
    {
        return $this->failedCalls($turn) >= ($limit ?? $this->limit)
            ? ToolOutcome::endingError($this->exhausted)
            : ToolOutcome::error($retry);
    }

    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls($this->tool, $this->decisions);
    }
}
