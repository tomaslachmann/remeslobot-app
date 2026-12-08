<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/**
 * Zakázka dostala jiný název. Název v logu není (ADR 0040), je jen u zakázky; podnět k zamyšlení
 * to není, přejmenování nic nového nenese.
 */
final class JobRenamed implements EventType, LinksAggregates
{
    use BelongsToJob;

    public function name(): string
    {
        return 'job.renamed';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [];
    }
}
