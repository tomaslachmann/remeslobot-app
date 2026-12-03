<?php

namespace App\Domain\Assistant\Tools\Attempts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na odpověď nástrojem (#854, #845). Nástroj na odpověď režimu se do rady k počtu
 * volání nepočítá ({@see TurnMode::answerTool()}), proto si neúspěšná podání hlídá sám, a to tímhle
 * počítadlem: počítá provedená volání nástroje, která v tahu skončila chybou, z kroků tahu, každý druh neúspěchu
 * ({@see AttemptFailure}) zvlášť proti jeho stropu (#1716): formální neúspěch pokus na nález nespotřebuje a naopak.
 * Formální neúspěch nástroj označí výslovně ({@see malformed()}); každý jiný se počítá jako nález, jako před #1716.
 * Dokud pokus zbývá, dostane Bára návod; s posledním tah končí. Nástroj, jehož tah chybou nekončí
 * (`$endsTurn` false: zprávu zákazníkovi z diktátu, #181, zálohuje odpověď řemeslníkovi), dostane
 * s posledním pokusem `$exhausted` jako obyčejnou chybu a tah jde dál.
 *
 * TODO(#1733): logika stropů je dočasně i ve švu odchozího textu (`OutgoingText` nad `Tally`, #1737); po převodu
 * hledání a diktátu zůstane tahle třída jen pro `DecidesTurn`.
 *
 * Tah, který chybou končí, má neúspěšných volání nejvýš (strop nálezů) + `$limit` − 1: posledním pokusem kteréhokoli
 * druhu tah skončí.
 */
final readonly class AnswerAttempts
{
    /**
     * @param  string  $tool  jméno nástroje, jehož volání se počítají
     * @param  int  $limit  kolik neúspěšných volání jednoho druhu tah unese; tím posledním pokusy došly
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

    /** Došly pokusy některého druhu? Pak volání nemá cenu ani zkoušet. */
    public function exhausted(AssistantTurn $turn): bool
    {
        return $this->spentOn($turn, $this->limit);
    }

    /**
     * Volání právě neprošlo a počítá se jako nález (i neúspěch bez druhu): s dalším pokusem dostane Bára `$retry`.
     * S posledním dostane `$exhausted` a `$reason`, bez výzvy, kterou by už nikdo neplnil; tah tím končí podle
     * `$endsTurn`. `$limit` je přísnější strop nálezů.
     */
    public function failed(AssistantTurn $turn, string $retry, ?string $reason = null, ?int $limit = null): ToolOutcome
    {
        return $this->after($turn, AttemptFailure::Finding, $limit ?? $this->limit, $retry, $reason);
    }

    /** Totéž pro nález kontroly tvrzení: krok tahu uloží jeho druh. */
    public function found(AssistantTurn $turn, string $retry, ?string $reason = null, ?int $limit = null): ToolOutcome
    {
        return $this->failed($turn, $retry, $reason, $limit)->failedAs(AttemptFailure::Finding);
    }

    /**
     * Formální neúspěch (chyba kontraktu, tvrzení bez opory, rada k tvrzení): volání nešlo ke kontrole. Počítá se proti
     * `$limit`, ne proti stropu nálezů; krok tahu uloží jeho druh.
     */
    public function malformed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->after($turn, AttemptFailure::Formal, $this->limit, $retry, $reason)->failedAs(AttemptFailure::Formal);
    }

    /**
     * Obnovený tah přehrává volání, které neúspěšný výsledek už má: mezi neúspěchy tahu je započítané i s druhem,
     * který krok uložil, druhý pokus nespotřebuje. Když jím pokusy jeho druhu došly, tah končí jako před pádem.
     * `$limit` je přísnější strop nálezů.
     */
    public function replayed(AssistantTurn $turn, string $retry, ?int $limit = null): ToolOutcome
    {
        return $this->spentOn($turn, $limit ?? $this->limit) ? $this->spent($this->exhausted) : ToolOutcome::error($retry);
    }

    private function after(AssistantTurn $turn, AttemptFailure $kind, int $limit, string $retry, ?string $reason): ToolOutcome
    {
        return $this->failedCalls($turn, $kind) + 1 >= $limit ? $this->spent(trim($this->exhausted.' '.$reason)) : ToolOutcome::error($retry);
    }

    /** Došly pokusy na nálezy (strop `$findings`), nebo formální? */
    private function spentOn(AssistantTurn $turn, int $findings): bool
    {
        return $this->failedCalls($turn, AttemptFailure::Finding) >= $findings || $this->failedCalls($turn, AttemptFailure::Formal) >= $this->limit;
    }

    /** Výsledek, když pokusy došly: konec tahu, nebo chyba, po které tah jde dál. */
    private function spent(string $text): ToolOutcome
    {
        return $this->endsTurn ? ToolOutcome::endingError($text) : ToolOutcome::error($text);
    }

    private function failedCalls(AssistantTurn $turn, AttemptFailure $kind): int
    {
        return $this->journal->steps($turn)->failedCalls($this->tool, $this->decisions, $kind);
    }
}
