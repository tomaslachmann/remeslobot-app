<?php

namespace App\Domain\Proposals;

/**
 * Karta, jejíž příkaz se neprovedl: řemeslník ji zamítl nebo stáhl, nebo schválená neprošla (#1072, zakladatel
 * 14. 11. 2026: „Ano, kromě stažení Bárou (Recommended)“). Kartu, kterou stáhla Bára nebo kód (vrácení přiřazení,
 * zastavený tah, nahrazení novější odpovědí), nepočítá: její věc převzalo něco jiného. Čte log ve firmě z kontextu.
 */
final readonly class NotCarriedOut
{
    public function __construct(private WithdrawnBy $withdrawnBy) {}

    public function is(Proposal $proposal): bool
    {
        return match ($proposal->outcome) {
            SettlementOutcome::Declined, SettlementOutcome::Failed => true,
            SettlementOutcome::Withdrawn => $this->withdrawnBy->person($proposal->id) !== null,
            SettlementOutcome::Approved, SettlementOutcome::Answered, null => false,
        };
    }
}
