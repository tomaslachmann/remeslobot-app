<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Obsah nabídky je osobní údaj: log nese jen vazby a číslo verze. */
final class QuoteCreated implements EventType, LinksAggregates
{
    public function name(): string
    {
        return 'quote.created';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'quote';
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'revision_id' => Field::id(), 'revision_no' => Field::integer()];
    }

    public function links(string $aggregateId, array $payload): array
    {
        return ['job_id' => is_string($payload['job_id']) ? $payload['job_id'] : null];
    }
}
