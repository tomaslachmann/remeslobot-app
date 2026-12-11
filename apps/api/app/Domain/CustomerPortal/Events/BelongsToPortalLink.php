<?php

namespace App\Domain\CustomerPortal\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Společné pro události odkazu do portálu: druh agregátu, payload jen s ID zakázky a příjemce
 * (token ani jeho otisk do logu nepatří) a typovaná vazba `job_id` pro časovou osu zakázky. Odkaz na člověka
 * zakázku nemá (`job_id` je `null`, #1881).
 * Třída s touto vlastností implementuje {@see LinksAggregates}.
 */
trait BelongsToPortalLink
{
    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'portal_link';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()->nullable(), 'person_id' => Field::id()];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string|null>
     */
    public function links(string $aggregateId, array $payload): array
    {
        $jobId = $payload['job_id'] ?? null;

        return ['job_id' => is_string($jobId) ? $jobId : null];
    }
}
