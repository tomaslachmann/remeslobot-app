<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy tahu na odpověď zákazníkovi (návrh §2.2, #854). Počítají se neúspěšná volání `reply_customer`
 * z kroků tahu, i neúspěšným návrhem karty (ten nástroj taky skládá). Nález kontroly nebo brány pokus
 * spotřebuje: po druhém nálezu tah končí ({@see ReplyCustomerTool::MAX_FINDINGS}). Chyba kontraktu
 * (zástupná místa, tvrzení bez opory, které tah nekončí, dvě předání) kontrolu nevolá a nic z ní neodejde, proto
 * poslední pokus nespotřebuje: tah má o jedno volání víc, víc ne ({@see ReplyCustomerTool::MAX_FAILED_CALLS}).
 * Kroky důvod neúspěchu neukládají, takže nález po chybě kontraktu končí tah stejně jako druhý nález.
 */
final readonly class ReplyAttempts
{
    public function __construct(private TurnJournal $journal, private GateDecisions $decisions) {}

    /** Došly pokusy? Pak volání nesmí ani ke kontrole (bez placeného volání modelu). */
    public function exhausted(AssistantTurn $turn): bool
    {
        return $this->failedCalls($turn) >= ReplyCustomerTool::MAX_FAILED_CALLS;
    }

    /**
     * Nález: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen `$reason`,
     * bez výzvy, kterou by už nikdo neplnil.
     */
    public function finding(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->failed($turn, ReplyCustomerTool::MAX_FINDINGS, $retry, $reason);
    }

    /** Chyba kontraktu: model dostane `$retry`, dokud má tah volání; pak tah končí a výsledek nese jen `$reason`. */
    public function malformed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->failed($turn, ReplyCustomerTool::MAX_FAILED_CALLS, $retry, $reason);
    }

    /**
     * Obnovený tah přehrává volání, které výsledek už má a neodešlo. Kroky důvod neukládají: když s ním
     * neúspěchy dosáhly na nálezy, bere se jako druhý nález a tah končí; jinak dostane model další pokus.
     */
    public function replayed(AssistantTurn $turn): ToolOutcome
    {
        return $this->failedCalls($turn) >= ReplyCustomerTool::MAX_FINDINGS
            ? ToolOutcome::endingError(ReplyCustomerTool::NO_ATTEMPTS)
            : ToolOutcome::error(ReplyCustomerTool::NOT_SENT);
    }

    private function failed(AssistantTurn $turn, int $limit, string $retry, ?string $reason): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= $limit
            ? ToolOutcome::endingError(trim(ReplyCustomerTool::NO_ATTEMPTS.' '.$reason))
            : ToolOutcome::error($retry);
    }

    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls(ReplyCustomerTool::NAME, $this->decisions);
    }
}
