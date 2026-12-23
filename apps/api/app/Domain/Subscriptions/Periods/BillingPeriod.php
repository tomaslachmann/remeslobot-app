<?php

namespace App\Domain\Subscriptions\Periods;

use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Období platby (CONTEXT: Období platby): jak dlouho jedna platba předplatného platí. Modul
 * v registru {@see BillingPeriods}; jádro se podle období nevětví. Minuty v ceně a strop
 * doplatku jsou měsíční bez ohledu na období platby.
 */
interface BillingPeriod extends Named
{
    /** Konec období, které začíná v `$start`; kalendářní měsíce počítá v pásmu, ve kterém `$start` je. */
    public function endsAt(CarbonImmutable $start): CarbonImmutable;

    /** Cena celého období v haléřích bez DPH z měsíční ceny `$monthlyPrice` (vize §9). */
    public function price(int $monthlyPrice): int;
}
