<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\LinksAggregates;

/**
 * Společné pro události agregátu zakázky: druh agregátu a typovaná vazba `job_id`
 * pro časovou osu zakázky (ADR 0038). Třída s touto vlastností implementuje
 * {@see LinksAggregates}; log vazbu jen zapíše.
 */
trait BelongsToJob
{
    public function aggregate(): string
    {
        return 'job';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string|null>
     */
    public function links(string $aggregateId, array $payload): array
    {
        return ['job_id' => $aggregateId];
    }
}
