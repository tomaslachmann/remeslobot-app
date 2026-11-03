<?php

namespace App\Domain\Files\Events;

trait LinksJobFromPayload
{
    public function links(string $aggregateId, array $payload): array
    {
        return ['job_id' => is_string($payload['job_id'] ?? null) ? $payload['job_id'] : null];
    }
}
