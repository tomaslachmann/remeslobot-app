<?php

namespace App\Domain\Ai\Internal\Spending\Rates;

use App\Domain\Ai\Internal\Spending\SpendAlarms;
use App\Domain\Ai\Spending\ExchangeRateMissing;
use App\Domain\Ai\Spending\SpendConversion;
use App\Support\Time\LocalDate;

/** Převod útraty na koruny podle uložených kurzů ČNB ({@see UsdRates}). */
final readonly class StoredSpendConversion implements SpendConversion
{
    public function __construct(private UsdRates $rates) {}

    public function hellers(int $microUsd, LocalDate $day): int
    {
        $rate = $this->rates->effectiveOn($day);
        if ($rate === null) {
            SpendAlarms::exchangeRateMissing($day);

            throw ExchangeRateMissing::on($day);
        }

        return $rate->hellers($microUsd);
    }
}
