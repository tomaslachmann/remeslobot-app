<?php

namespace App\Domain\Crystallization\Rules\Price;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceValue;

/**
 * Do ceníku jde jen cena za jednotku: cena za celý řádek nebo nejasná je u položky ceníku
 * nejasný slot. Kód reaguje jen na pole `relation`, nikdy na předložky v textu (návrh §3.4).
 */
final readonly class PriceNotPerUnitRule implements ValueRule
{
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $relation = $value->data['relation'] ?? null;

        if (! is_string($relation) || $relation === PriceValue::PER_UNIT) {
            return null;
        }

        return new SlotQuestion($slot, 'Kolik to dělá za jednotku?');
    }
}
