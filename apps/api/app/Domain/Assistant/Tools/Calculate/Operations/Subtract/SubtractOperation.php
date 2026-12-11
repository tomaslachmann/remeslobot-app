<?php

namespace App\Domain\Assistant\Tools\Calculate\Operations\Subtract;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperation;
use App\Domain\Documents\Totals\ExactAmount;

/** Rozdíl dvou částek: první minus druhá. */
final readonly class SubtractOperation implements CalculationOperation
{
    public function name(): string
    {
        return 'subtract';
    }

    public function description(): string
    {
        return 'subtract: rozdíl, přesně dvě částky v amounts, první minus druhá';
    }

    public function calculate(array $amounts, ?string $quantity): int
    {
        if (count($amounts) !== 2 || $quantity !== null) {
            throw new Rejection('invalid_calculation', 'Rozdíl chce přesně dvě částky v amounts (první minus druhá) a žádné množství (quantity).');
        }

        return ExactAmount::subtract($amounts[0], $amounts[1]);
    }
}
