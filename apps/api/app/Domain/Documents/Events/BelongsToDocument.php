<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Společné pro události dokladu: druh agregátu, payload jen s vazbou na zakázku a jménem typu dokladu
 * (obsah dokladu je osobní údaj) a typovaná vazba `job_id`, aby doklad byl na časové ose zakázky.
 * Třída s touto vlastností implementuje {@see LinksAggregates}.
 */
trait BelongsToDocument
{
    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'document';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'doc_type' => Field::code()];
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
