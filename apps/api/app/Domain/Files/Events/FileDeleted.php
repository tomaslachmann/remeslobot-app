<?php

namespace App\Domain\Files\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

final class FileDeleted implements EventType, LinksAggregates
{
    public function name(): string
    {
        return 'file.deleted';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'file';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()->nullable()];
    }

    public function links(string $aggregateId, array $payload): array
    {
        return ['job_id' => is_string($payload['job_id'] ?? null) ? $payload['job_id'] : null];
    }
}
