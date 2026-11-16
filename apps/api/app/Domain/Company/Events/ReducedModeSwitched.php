<?php

namespace App\Domain\Company\Events;

use App\Domain\Company\CompanyMode;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Přepínač úsporného režimu firmy (#1118): firma do něj vstoupila, změnil se důvod, nebo se vrátila.
 * Jen stav, kód důvodu a verze firmy (ADR 0040).
 */
final class ReducedModeSwitched implements EventType
{
    public function name(): string
    {
        return 'company.reduced_mode_switched';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return [
            'mode' => Field::oneOf(...CompanyMode::cases()),
            // Důvod úsporného režimu; po návratu `null`.
            'reason' => Field::code()->nullable(),
            'version' => Field::integer(),
        ];
    }
}
