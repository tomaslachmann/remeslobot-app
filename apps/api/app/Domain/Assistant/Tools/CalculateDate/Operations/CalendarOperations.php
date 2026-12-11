<?php

namespace App\Domain\Assistant\Tools\CalculateDate\Operations;

use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů počítání s daty nástroje `calculate_date` pod tagem {@see self::TAG}. Nástroj operaci jen najde podle jména.
 *
 * @extends NamedRegistry<CalendarOperation>
 */
final class CalendarOperations extends NamedRegistry
{
    /** Tag modulů registru v kontejneru. */
    public const string TAG = 'assistant.calendar_operations';

    protected function kind(): string
    {
        return 'Počítání s daty';
    }

    protected function type(): string
    {
        return CalendarOperation::class;
    }
}
