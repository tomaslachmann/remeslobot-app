<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na odpověď zákazníkovi (návrh §2.2, #854). Počítají se neúspěšná volání `reply_customer`
 * z kroků tahu, i neúspěšným návrhem karty (ten nástroj taky skládá). Nález kontroly nebo brány pokus
 * spotřebuje: po druhém nálezu tah končí ({@see ReplyCustomerTool::MAX_FINDINGS}). Chyba kontraktu
 * (zástupná místa, tvrzení bez opory, které tah nekončí, dvě předání) kontrolu nevolá a nic z ní neodejde, proto
 * poslední pokus nespotřebuje: tah má o jedno volání víc, víc ne ({@see ReplyCustomerTool::MAX_FAILED_CALLS}).
 * Kroky důvod neúspěchu neukládají, takže nález po chybě kontraktu končí tah stejně jako druhý nález.
 * Počítá sdílené {@see AnswerAttempts}; tady jsou jen stropy a slova odpovědi zákazníkovi.
 */
final readonly class ReplyAttempts
{
    private AnswerAttempts $attempts;

    public function __construct(TurnJournal $journal, GateDecisions $decisions)
    {
        $this->attempts = new AnswerAttempts($journal, $decisions, ReplyCustomerTool::NAME, ReplyCustomerTool::MAX_FAILED_CALLS, ReplyCustomerTool::NO_ATTEMPTS);
    }

    /** Došly pokusy? Pak volání nesmí ani ke kontrole (bez placeného volání modelu). */
    public function exhausted(AssistantTurn $turn): bool
    {
        return $this->attempts->exhausted($turn);
    }

    /**
     * Nález: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen `$reason`,
     * bez výzvy, kterou by už nikdo neplnil.
     */
    public function finding(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->attempts->failed($turn, $retry, $reason, ReplyCustomerTool::MAX_FINDINGS);
    }

    /** Chyba kontraktu: model dostane `$retry`, dokud má tah volání; pak tah končí a výsledek nese jen `$reason`. */
    public function malformed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->attempts->failed($turn, $retry, $reason);
    }

    /**
     * Obnovený tah přehrává volání, které výsledek už má a neodešlo. Kroky důvod neukládají: když s ním
     * neúspěchy dosáhly na nálezy, bere se jako druhý nález a tah končí; jinak dostane model další pokus.
     */
    public function replayed(AssistantTurn $turn): ToolOutcome
    {
        return $this->attempts->replayed($turn, ReplyCustomerTool::NOT_SENT, ReplyCustomerTool::MAX_FINDINGS);
    }
}
