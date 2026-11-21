<?php

namespace App\Domain\Quotes\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Společné pro události nabídky: druh agregátu, payload jen s vazbami a číslem verze (obsah nabídky je
 * osobní údaj) a typovaná vazba `job_id`, aby nabídka byla na časové ose zakázky. Třída s touto
 * vlastností implementuje {@see LinksAggregates}.
 */
trait BelongsToQuote
{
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
