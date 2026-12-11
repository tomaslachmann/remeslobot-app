<?php

namespace App\Domain\Assistant\Tools\Calculate\Operations;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ExactAmount;
use App\Support\Registry\Named;

/**
 * Druh výpočtu kalkulačky `calculate`: jméno je hodnota argumentu `operation`. Počítá kód celočíselně
 * v haléřích ({@see ExactAmount}), model nikdy.
 */
interface CalculationOperation extends Named
{
    /** Věta pro model do popisu nástroje: co operace dělá a jaké částky chce. */
    public function description(): string;

    /**
     * @param  list<int>  $amounts  částky v haléřích v pořadí, jak je model poslal
     * @param  string|null  $quantity  množství jako desetinný řetězec, když ho model poslal
     * @return int výsledek v haléřích
     *
     * @throws Rejection vstup nesedí k operaci nebo se výsledek nevejde do `bigint`; věta je pro model
     */
    public function calculate(array $amounts, ?string $quantity): int;
}
