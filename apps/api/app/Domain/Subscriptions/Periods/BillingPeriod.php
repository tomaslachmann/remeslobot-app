<?php

namespace App\Domain\Subscriptions\Periods;

use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Období platby (CONTEXT: Období platby): jak dlouho jedna platba předplatného platí. Modul
 * v registru {@see BillingPeriods}; jádro se podle období nevětví. Minuty v ceně a strop
 * doplatku jsou měsíční bez ohledu na období platby.
 *
 * TODO(#319): cenu za období (roční platba = 10 měsíčních cen, vize §9) přidá platba #319.
 */
interface BillingPeriod extends Named
{
    /** Konec období, které začíná v `$start`; kalendářní měsíce počítá v pásmu, ve kterém `$start` je. */
    public function endsAt(CarbonImmutable $start): CarbonImmutable;
}
