<?php

namespace App\Domain\Assistant\Tools\Attempts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecidesTurn;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na zápis rozhodnutí myslícího tahu ({@see DecidesTurn}: `stay_silent`, `revisit_at`). Nástroj na odpověď
 * režimu se do rady k počtu volání nepočítá, proto si neúspěšná podání hlídá sám, a to tímhle počítadlem: počítá
 * provedená volání nástroje, která v tahu skončila chybou, z kroků tahu. Dokud pokus zbývá, dostane Bára návod;
 * s posledním tah končí. Text, který odchází člověku, počítá šev odchozího textu ({@see OutgoingText}), ne tohle.
 */
final readonly class AnswerAttempts
{
    /**
     * @param  string  $tool  jméno nástroje, jehož volání se počítají
     * @param  int  $limit  kolik neúspěšných volání tah unese; tím posledním pokusy došly
     * @param  string  $exhausted  co Bára dostane, když pokusy došly
     */
    public function __construct(
        private TurnJournal $journal,
        private GateDecisions $decisions,
        private string $tool,
        private int $limit,
        private string $exhausted,
    ) {}

    /** Volání právě neprošlo: s dalším pokusem dostane Bára `$retry`, s posledním `$exhausted` a tah končí. */
    public function failed(AssistantTurn $turn, string $retry): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= $this->limit ? ToolOutcome::endingError($this->exhausted) : ToolOutcome::error($retry);
    }

    /**
     * Obnovený tah přehrává volání, které neúspěšný výsledek už má: mezi neúspěchy tahu je započítané, druhý pokus
     * nespotřebuje. Když jím pokusy došly, tah končí jako před pádem.
     */
    public function replayed(AssistantTurn $turn, string $retry): ToolOutcome
    {
        return $this->failedCalls($turn) >= $this->limit ? ToolOutcome::endingError($this->exhausted) : ToolOutcome::error($retry);
    }

    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls($this->tool, $this->decisions);
    }
}
