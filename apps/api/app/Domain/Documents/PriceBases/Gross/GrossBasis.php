<?php

namespace App\Domain\Documents\PriceBases\Gross;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\VatModes\VatMode;

/** Ceny s DPH, výpočet shora podle § 37 ZDPH: součet položek je celkem, základ se dopočítá. */
final class GrossBasis implements PriceBasis
{
    public function name(): string
    {
        return 'gross';
    }

    public function assertAllows(VatMode $mode): void
    {
        if (! $mode->allowsGrossPrices()) {
            throw new Rejection('gross_prices_not_allowed', 'V tomhle režimu DPH nejde zadat cenu s DPH, zadej ji bez DPH.', ['vat_mode' => $mode->name()]);
        }
    }

    public function vat(int $amount, int $rateBp): int
    {
        return ExactAmount::mulDiv($amount, $rateBp, self::WHOLE_BP + $rateBp);
    }

    /** Základ je zbytek, aby základ + DPH dalo přesně součet položek. */
    public function base(int $amount, int $vat): int
    {
        return ExactAmount::subtract($amount, $vat);
    }

    public function excludesVat(): bool
    {
        return false;
    }

    public function spoken(): string
    {
        return 's DPH';
    }
}
