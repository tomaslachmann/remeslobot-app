<?php

namespace Tests\Support\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Testovací typ události jiného agregátu, který sám deklaruje vazbu na zakázku z payloadu
 * (jako budoucí `quote.sent`). Sloupec vazby jde v testu přepnout přes `$column`;
 * registruje ho {@see TestEvents::register()}.
 */
final class LinkedTestEvent implements EventType, LinksAggregates
{
    public static string $column = 'job_id';

    public function name(): string
    {
        return 'test.linked';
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
        return ['job_id' => Field::id()];
    }

    public function links(string $aggregateId, array $payload): array
    {
        $jobId = $payload['job_id'] ?? null;

        return [self::$column => is_string($jobId) ? $jobId : null];
    }
}
