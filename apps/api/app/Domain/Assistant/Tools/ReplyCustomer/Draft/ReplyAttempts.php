<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\CheckedText\TextAttempts;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na odpověď zákazníkovi (návrh §2.2, #854). Počítají se neúspěšná volání `reply_customer`
 * z kroků tahu, i neúspěšným návrhem karty (ten nástroj taky skládá), každý druh zvlášť (#1716, zakladatel 1. 12. 2026:
 * „Ano, zvlášť (Doporučeno)“). Nález kontroly nebo brány pokus spotřebuje: po druhém nálezu tah končí
 * ({@see ReplyCustomerTool::MAX_FINDINGS}). Formální neúspěch (zástupná místa, tvrzení bez opory, které tah nekončí,
 * rada k tvrzení, dvě předání) kontrolu nevolá a nic z ní neodejde: pokus na nález nespotřebuje a má vlastní strop
 * ({@see ReplyCustomerTool::MAX_FAILED_CALLS}). Krok tahu druh uloží, takže obnovený tah počítá stejně jako před pádem.
 * Počítá sdílené {@see AnswerAttempts}; tady jsou jen stropy a slova odpovědi zákazníkovi.
 */
final readonly class ReplyAttempts implements TextAttempts
{
    private AnswerAttempts $attempts;

    public function __construct(TurnJournal $journal, GateDecisions $decisions)
    {
        $this->attempts = new AnswerAttempts($journal, $decisions, ReplyCustomerTool::NAME, ReplyCustomerTool::MAX_FAILED_CALLS, ReplyCustomerTool::NO_ATTEMPTS);
    }

    /**
     * Nález: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen `$reason`,
     * bez výzvy, kterou by už nikdo neplnil.
     */
    public function finding(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->attempts->found($turn, $retry, $reason, ReplyCustomerTool::MAX_FINDINGS);
    }

    /** Formální neúspěch: model dostane `$retry`, dokud má pokus; pak tah končí a výsledek nese jen `$reason`. */
    public function malformed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->attempts->malformed($turn, $retry, $reason);
    }

    /**
     * Obnovený tah přehrává volání, které výsledek už má a neodešlo. Druh neúspěchu je v kroku: když jím pokusy jeho
     * druhu došly, tah končí jako před pádem; jinak dostane model další pokus.
     */
    public function replayed(AssistantTurn $turn): ToolOutcome
    {
        return $this->attempts->replayed($turn, ReplyCustomerTool::NOT_SENT, ReplyCustomerTool::MAX_FINDINGS);
    }
}
