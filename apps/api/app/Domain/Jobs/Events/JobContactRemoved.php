<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Kontaktní osoba byla od zakázky odpojena. V logu je jen ID člověka (ADR 0040).
 */
final class JobContactRemoved implements EventType, LinksAggregates
{
    use BelongsToJob;

    public function name(): string
    {
        return 'job.contact_removed';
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
