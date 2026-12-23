<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;

/**
 * Model doplnil krátké jméno, iniciálu a tvary jména, nebo řemeslník potvrdil oslovení (#56). V payloadu nejsou (ADR 0040).
 */
final class PersonNameFormsRecorded implements EventType
{
    public function name(): string
    {
        return 'person.name_forms_recorded';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'person';
    }

    public function payload(): array
    {
        return [];
    }
}
