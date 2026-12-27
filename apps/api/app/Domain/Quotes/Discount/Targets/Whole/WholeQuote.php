<?php

namespace App\Domain\Quotes\Discount\Targets\Whole;

use App\Domain\Quotes\Discount\Targets\DiscountTarget;

/** Sleva z celé nabídky: platí na všechny položky a její řádek je na konci. */
final readonly class WholeQuote implements DiscountTarget
{
    public static function key(): string
    {
        return 'quote';
    }

    public static function from(array $stored): self
    {
        return new self;
    }

    public function data(): array
    {
        return [];
    }

    public function scope(array $items): array
    {
        return array_keys($items);
    }

    public function title(string $discount): string
    {
        return $discount;
    }

    public function spoken(): string
    {
        return '';
    }

    public function following(array $before, array $after): self
    {
        return $this;
    }
}
