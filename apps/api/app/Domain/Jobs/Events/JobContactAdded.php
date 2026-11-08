<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * K zakázce přibyla kontaktní osoba. Poznámka ani jméno v payloadu nejsou (ADR 0040),
 * v logu je jen ID člověka.
 */
final class JobContactAdded implements Cueing, LinksAggregates
{
    use BelongsToJob, CuesJob;

    public function name(): string
    {
        return 'job.contact_added';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['person_id' => Field::id()];
    }
}
