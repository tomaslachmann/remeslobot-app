<?php

namespace App\Domain\Subscriptions\Periods;

use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Období platby (CONTEXT: Období platby): jak dlouho jedna platba předplatného platí a kolik se
 * za ni platí. Modul v registru {@see BillingPeriods}; jádro se podle období nevětví.
 */
interface BillingPeriod extends Named
{
    /** Konec období, které začíná v `$start`; kalendářní měsíce počítá v pásmu, ve kterém `$start` je. */
    public function endsAt(CarbonImmutable $start): CarbonImmutable;

    /** Cena za celé období v haléřích bez DPH z měsíční ceny cenového bodu. */
    public function price(int $monthlyPrice): int;
}
