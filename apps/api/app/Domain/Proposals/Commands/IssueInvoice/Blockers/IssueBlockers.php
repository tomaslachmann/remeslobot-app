<?php

namespace App\Domain\Proposals\Commands\IssueInvoice\Blockers;

use App\Domain\Proposals\Commands\IssueInvoice\Blockers\BankAccount\BankAccountBlocker;
use App\Domain\Proposals\Commands\IssueInvoice\Blockers\EstimatedVatRate\EstimatedVatRateBlocker;
use App\Domain\Proposals\Commands\IssueInvoice\Blockers\RequiredDetails\RequiredDetailsBlocker;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceDraftFacts;

/**
 * Registr důvodů, které brání vystavení faktury z karty ({@see IssueBlocker}). Nový důvod = nový modul a řádek tady.
 */
final class IssueBlockers
{
    /** @var list<class-string<IssueBlocker>> v pořadí, v jakém je karta ukáže */
    private const array MODULES = [EstimatedVatRateBlocker::class, RequiredDetailsBlocker::class, BankAccountBlocker::class];

    /**
     * Všechny důvody na konceptu v pořadí modulů.
     *
     * @return list<array{code: string, reason: string}>
     */
    public static function of(InvoiceDraftFacts $facts): array
    {
        return array_merge([], ...array_map(fn (string $module) => app($module)->reasons($facts), self::MODULES));
    }
}
