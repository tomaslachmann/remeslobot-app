<?php

namespace App\Domain\Documents\PriceBases\Net;

use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\VatModes\VatMode;

/** Ceny bez DPH, výpočet zdola: součet položek je základ. */
final class NetBasis implements PriceBasis
{
    public function name(): string
    {
        return 'net';
    }

    public function assertAllows(VatMode $mode): void {}

    public function vat(int $amount, int $rateBp): int
    {
        return ExactAmount::mulDiv($amount, $rateBp, self::WHOLE_BP);
    }

    public function base(int $amount, int $vat): int
    {
        return $amount;
    }

    public function excludesVat(): bool
    {
        return true;
    }

    public function spoken(): string
    {
        return 'bez DPH';
    }
}
