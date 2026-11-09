<?php

namespace App\Domain\Crystallization\Rules\Quantity;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Units\Quantity\Quantity;

/** Množství ≤ 0 je nejasné (ADR 0042, návrh §3.3). Hodnota, která není číslo, pravidlu nepatří. */
final readonly class NonPositiveQuantityRule implements ValueRule
{
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $quantity = $value->data['value'] ?? null;

        if (! is_int($quantity) && ! is_float($quantity) || $quantity > 0) {
            return null;
        }

        $spoken = (new Quantity($quantity))->spoken();

        return new SlotQuestion($slot, "Množství mi vyšlo {$spoken}. Kolik to má být?");
    }
}
