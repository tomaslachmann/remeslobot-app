<?php

namespace App\Domain\Assistant\Tools\Calculate\Operations\Multiply;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperation;
use App\Domain\Documents\Totals\LineItem;
use InvalidArgumentException;

/** Násobek: jednotková cena × množství, zaokrouhlený stejně jako částka položky faktury ({@see LineItem::amount()}). */
final readonly class MultiplyOperation implements CalculationOperation
{
    public function name(): string
    {
        return 'multiply';
    }

    public function description(): string
    {
        return 'multiply: násobek, jedna částka v amounts (cena za jednotku) krát množství v quantity';
    }

    public function calculate(array $amounts, ?string $quantity): int
    {
        if (count($amounts) !== 1 || $quantity === null) {
            throw new Rejection('invalid_calculation', 'Násobek chce přesně jednu částku v amounts (cenu za jednotku) a množství v quantity.');
        }

        try {
            // Položka bez DPH: počítá se jen množství × cena, režim DPH do částky položky nevstupuje.
            return (new LineItem($quantity, $amounts[0], 'non_payer'))->amount();
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_calculation', 'Množství v quantity musí být desetinné číslo s tečkou, nejvýš na tři desetinná místa, třeba "2.5".');
        }
    }
}
