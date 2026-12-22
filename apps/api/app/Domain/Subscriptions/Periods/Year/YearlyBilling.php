<?php

namespace App\Domain\Subscriptions\Periods\Year;

use App\Domain\Subscriptions\Periods\BillingPeriod;
use Carbon\CarbonImmutable;

/** Roční platba: dvanáct měsíců, z toho dva zdarma (vize §9). */
final class YearlyBilling implements BillingPeriod
{
    public const string NAME = 'year';

    /** Kolik měsíčních cen rok stojí. */
    private const int PAID_MONTHS = 10;

    public function name(): string
    {
        return self::NAME;
    }

    public function endsAt(CarbonImmutable $start): CarbonImmutable
    {
        return $start->addYearNoOverflow();
    }

    public function price(int $monthlyPrice): int
    {
        return self::PAID_MONTHS * $monthlyPrice;
    }
}
