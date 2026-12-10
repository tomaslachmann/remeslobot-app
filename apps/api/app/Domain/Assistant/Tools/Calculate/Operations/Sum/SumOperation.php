<?php

namespace App\Domain\Assistant\Tools\Calculate\Operations\Sum;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperation;
use App\Domain\Documents\Totals\ExactAmount;

/** Součet dvou a více částek. */
final readonly class SumOperation implements CalculationOperation
{
    public function name(): string
    {
        return 'sum';
    }

    public function description(): string
    {
        return 'sum: součet dvou a více částek (amounts)';
    }

    public function calculate(array $amounts, ?string $quantity): int
    {
        if (count($amounts) < 2 || $quantity !== null) {
            throw new Rejection('invalid_calculation', 'Součet chce aspoň dvě částky v amounts a žádné množství (quantity).');
        }

        return ExactAmount::sum($amounts);
    }
}
