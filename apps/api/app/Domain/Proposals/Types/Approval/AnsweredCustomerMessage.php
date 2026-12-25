<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\WithdrawnBy;

/**
 * Karta schválení jako odpověď na zprávu zákazníka (#801): jediná definice, kterou {@see ApprovalType} používá pro odkaz
 * na zprávu zákazníka, nahrazení starší čekající odpovědi (#1990) i „zákazník zůstal čekat“ (#1072). Karta odpovědi je
 * karta, jejíž příkaz odpovídá na zprávu zákazníka ({@see AnswersCustomerMessage}) a na nějakou opravdu odkazuje.
 */
final readonly class AnsweredCustomerMessage
{
    public function __construct(private WithdrawnBy $withdrawnBy) {}

    /**
     * Zpráva zákazníka, na kterou uložený příkaz karty odpovídá; `null` u jiné karty nebo obsahu, který dnešní tvar nepřečte.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public function inputOf(?array $stored): ?string
    {
        return $stored !== null && $stored[0] instanceof AnswersCustomerMessage ? $stored[0]->customerInputId($stored[1]->input) : null;
    }

    /**
     * Karta odpovědi (`$inputId` není `null`), která neodešla: řemeslník ji zamítl nebo stáhl, nebo schválená neprošla
     * (#1072, zakladatel 14. 11. 2026: „Ano, kromě stažení Bárou (Recommended)“). Kartu, kterou stáhla Bára (vrácení
     * přiřazení, zastavený tah, nahrazení novější odpovědí), zákazník nečeká: dostal šablonu předání nebo novou odpověď.
     */
    public function leavesWaiting(Proposal $proposal, ?string $inputId): bool
    {
        return $inputId !== null && $this->unsent($proposal);
    }

    /** Zpráva z karty neodešla: řemeslník ji zamítl nebo stáhl, nebo schválená neprošla. Kartu staženou Bárou nepočítá. */
    public function unsent(Proposal $proposal): bool
    {
        return match ($proposal->outcome) {
            SettlementOutcome::Declined, SettlementOutcome::Failed => true,
            SettlementOutcome::Withdrawn => $this->withdrawnBy->person($proposal->id) !== null,
            SettlementOutcome::Approved, SettlementOutcome::Answered, null => false,
        };
    }
}
