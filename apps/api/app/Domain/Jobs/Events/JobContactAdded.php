<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * K zakázce přibyla kontaktní osoba. Poznámka ani jméno v payloadu nejsou (ADR 0040),
 * v logu je jen ID člověka.
 */
final class JobContactAdded implements EventType
{
    public function name(): string
    {
        return 'job.contact_added';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'job';
    }

    public function payload(): array
    {
        return ['person_id' => Field::id()];
    }
}
