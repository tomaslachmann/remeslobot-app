<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Zakázka dostala místo realizace, nebo se změnilo. V logu je jen to, jestli je ověřené: adresa
 * ani `place_id` jsou údaj o zákazníkovi a zůstávají u zakázky (ADR 0040).
 */
final class JobSiteSet implements EventType, LinksAggregates
{
    use BelongsToJob;

    public function name(): string
    {
        return 'job.site_set';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['verified' => Field::boolean()];
    }
}
