<?php

namespace App\Domain\Assistant\Tools\Calculate\Operations;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů výpočtu kalkulačky pod {@see AssistantServiceProvider::CALCULATIONS}. Nástroj operaci jen najde podle jména.
 *
 * @extends NamedRegistry<CalculationOperation>
 */
final class CalculationOperations extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Výpočet kalkulačky';
    }

    protected function type(): string
    {
        return CalculationOperation::class;
    }
}
