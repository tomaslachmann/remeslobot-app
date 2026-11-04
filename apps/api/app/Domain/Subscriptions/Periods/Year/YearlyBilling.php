<?php

namespace App\Domain\Subscriptions\Periods\Year;

use App\Domain\Subscriptions\Periods\BillingPeriod;
use Carbon\CarbonImmutable;

/** Roční platba: dvanáct měsíců, z toho dva zdarma (vize §9; cenu přidá #319). */
final class YearlyBilling implements BillingPeriod
{
    public const string NAME = 'year';

    public function name(): string
    {
        return self::NAME;
    }

    public function endsAt(CarbonImmutable $start): CarbonImmutable
    {
        return $start->addYearNoOverflow();
    }
}
