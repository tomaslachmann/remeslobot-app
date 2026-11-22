<?php

namespace App\Domain\Assistant\Tools\Attempts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na odpověď nástrojem (#854, #845). Nástroj na odpověď režimu se do rady k počtu
 * volání nepočítá ({@see TurnMode::answerTool()}), proto si neúspěšná podání hlídá sám, a to tímhle
 * počítadlem: počítá provedená volání nástroje, která v tahu skončila chybou, z kroků tahu.
 * Dokud pokus zbývá, dostane Bára návod; s posledním tah končí. Nástroj, jehož tah chybou nekončí
 * (`$endsTurn` false: zprávu zákazníkovi z diktátu, #181, zálohuje odpověď řemeslníkovi), dostane
 * s posledním pokusem `$exhausted` jako obyčejnou chybu a tah jde dál.
 */
final readonly class AnswerAttempts
{
    /**
     * @param  string  $tool  jméno nástroje, jehož volání se počítají
     * @param  int  $limit  kolik neúspěšných volání tah unese; tím posledním pokusy došly
     * @param  string  $exhausted  co Bára dostane, když pokusy došly
     * @param  bool  $endsTurn  končí tah tím, že pokusy došly?
     */
    public function __construct(
        private TurnJournal $journal,
        private GateDecisions $decisions,
        private string $tool,
        private int $limit,
        private string $exhausted,
        private bool $endsTurn = true,
    ) {}

    /** Došly pokusy? Pak volání nemá cenu ani zkoušet. */
    public function exhausted(AssistantTurn $turn): bool
    {
        return $this->failedCalls($turn) >= $this->limit;
    }

    /**
     * Volání právě neprošlo: s dalším pokusem dostane Bára `$retry`. S posledním dostane `$exhausted`
     * a `$reason`, bez výzvy, kterou by už nikdo neplnil; tah tím končí podle `$endsTurn`. `$limit` je
     * přísnější strop pro tenhle druh neúspěchu.
     */
    public function failed(AssistantTurn $turn, string $retry, ?string $reason = null, ?int $limit = null): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= ($limit ?? $this->limit)
            ? $this->spent(trim($this->exhausted.' '.$reason))
            : ToolOutcome::error($retry);
    }

    /**
     * Obnovený tah přehrává volání, které neúspěšný výsledek už má: mezi neúspěchy tahu je
     * započítané, druhý pokus nespotřebuje.
     */
    public function replayed(AssistantTurn $turn, string $retry, ?int $limit = null): ToolOutcome
    {
        return $this->failedCalls($turn) >= ($limit ?? $this->limit)
            ? $this->spent($this->exhausted)
            : ToolOutcome::error($retry);
    }

    /** Výsledek, když pokusy došly: konec tahu, nebo chyba, po které tah jde dál. */
    private function spent(string $text): ToolOutcome
    {
        return $this->endsTurn ? ToolOutcome::endingError($text) : ToolOutcome::error($text);
    }

    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls($this->tool, $this->decisions);
    }
}
