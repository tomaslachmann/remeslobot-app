<?php

namespace App\Domain\HandoverProtocols\Events;

use App\Domain\Events\LinksAggregates;

/**
 * Společné pro události předávacího protokolu: druh agregátu a typovaná vazba `job_id`, aby protokol byl na
 * časové ose zakázky. Text práce, výhrady ani fotky do logu nepatří (ADR 0040). Třída s touto vlastností
 * implementuje {@see LinksAggregates}.
 */
trait BelongsToHandoverProtocol
{
    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'handover_protocol';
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
