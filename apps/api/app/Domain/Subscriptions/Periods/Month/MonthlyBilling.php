<?php

namespace App\Domain\Subscriptions\Periods\Month;

use App\Domain\Subscriptions\Periods\BillingPeriod;
use Carbon\CarbonImmutable;

/** Měsíční platba: jeden kalendářní měsíc za měsíční cenu. */
final class MonthlyBilling implements BillingPeriod
{
    public const string NAME = 'month';

    public function name(): string
    {
        return self::NAME;
    }

    public function endsAt(CarbonImmutable $start): CarbonImmutable
    {
        return $start->addMonthNoOverflow();
    }

    public function price(int $monthlyPrice): int
    {
        return $monthlyPrice;
    }
}
