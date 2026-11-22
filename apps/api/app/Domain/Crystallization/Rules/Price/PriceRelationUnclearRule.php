<?php

namespace App\Domain\Crystallization\Rules\Price;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceValue;

/**
 * Řečená cena řádku dokladu s nejasným vztahem k řádku je nejasný slot (návrh §3.4: „`nejasne` = otázka“): bez
 * otázky by řádek jen vypadl z náhledu částek a řemeslník by cenu musel říct znovu (#99). Možnosti jsou táž cena
 * za jednotku a za celý řádek. Nejasné je všechno mimo ty dva vztahy, i cena bez pole `relation` nebo s neznámým
 * vztahem: náhled s ní počítat neumí. Kód reaguje jen na pole `relation`, nikdy na předložky v textu.
 */
final readonly class PriceRelationUnclearRule implements ValueRule
{
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        if (in_array($value->data['relation'] ?? null, [PriceValue::PER_UNIT, PriceValue::PER_LINE], true)) {
            return null;
        }

        return new SlotQuestion($slot, 'Je ta cena za jednotku, nebo za celý řádek?', [
            new SlotValue([...$value->data, 'relation' => PriceValue::PER_UNIT]),
            new SlotValue([...$value->data, 'relation' => PriceValue::PER_LINE]),
        ]);
    }
}
