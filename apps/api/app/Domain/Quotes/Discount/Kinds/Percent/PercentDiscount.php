<?php

namespace App\Domain\Quotes\Discount\Kinds\Percent;

use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\RecapRow;
use App\Domain\Documents\Totals\SpokenPercent;
use App\Domain\Quotes\Discount\Discount;

/**
 * Sleva v procentech, v setinách procenta. Počítá se ze součtu řádků, jak je zadává základ ceny (half-up na haléř):
 * procento z ceny bez DPH je totéž procento z ceny s DPH, takže na DPH nezáleží.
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

    public function price(int $entered, RecapRow $row): int
    {
        return $entered;
    }

    public function reduction(int $price, string $spoken): int
    {
        return ExactAmount::mulDiv($price, $this->basisPoints, PriceBasis::WHOLE_BP);
    }

    public function meanings(): array
    {
        return [self::WITH_VAT => $this];
    }

    public function fixed(): bool
    {
        return false;
    }

    public function reducedTo(int $left): self
    {
        return $this;
    }

    public function meaning(): string
    {
        return self::WITH_VAT;
    }

    public function half(): ?self
    {
        return self::from(intdiv($this->basisPoints, 2));
    }

    public function spoken(): string
    {
        return SpokenPercent::of($this->basisPoints);
    }

    public function label(bool $taxed): string
    {
        return $this->spoken();
    }
}
