<?php

namespace App\Domain\Quotes\Discount\Kinds\Percent;

use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\SpokenPercent;
use App\Domain\Quotes\Discount\Discount;

/**
 * Sleva v procentech, v setinách procenta. Cílem je procento z každé položky, ne částka: haléře, které
 * nejde rozdělit, se nedohánějí ({@see self::target()}).
 */
final readonly class PercentDiscount implements Discount
{
    /** @param  int<1, 10000>  $basisPoints */
    public function __construct(private int $basisPoints) {}

    public static function field(): string
    {
        return 'discount_bp';
    }

    public static function from(int $value): ?self
    {
        return $value < 1 || $value > PriceBasis::WHOLE_BP ? null : new self($value);
    }

    public function value(): int
    {
        return $this->basisPoints;
    }

    public function share(ComputedTotals $whole): array
    {
        return [PriceBasis::WHOLE_BP - $this->basisPoints, PriceBasis::WHOLE_BP];
    }

    public function price(ComputedTotals $totals): int
    {
        return $totals->payable;
    }

    public function target(ComputedTotals $whole): ?int
    {
        return null;
    }

    public function reached(ComputedTotals $whole, ComputedTotals $after): self
    {
        return $this;
    }

    public function meanings(): array
    {
        return [self::WITH_VAT => $this];
    }

    public function half(): ?self
    {
        return self::from(intdiv($this->basisPoints, 2));
    }

    public function spoken(): string
    {
        return SpokenPercent::of($this->basisPoints);
    }
}
