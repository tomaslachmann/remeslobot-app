<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Events\LinksAggregates;

/**
 * Společné pro události termínu: druh agregátu a typovaná vazba `job_id` z payloadu, aby
 * termín byl na časové ose zakázky (ADR 0038, upřesnění #145). Třída s touto vlastností
 * implementuje {@see LinksAggregates}.
 */
trait BelongsToAppointment
{
    public function aggregate(): string
    {
        return 'appointment';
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
