<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;

/**
 * Zakázka změnila stav. `overridden` říká, že stav přepsal člověk, ne automatický přechod;
 * `close_reason` je jen u ztracené a zrušené zakázky. Volná poznámka v payloadu není (ADR 0040).
 */
final class JobStatusChanged implements Cueing, LinksAggregates
{
    use BelongsToJob, CuesJob;

    public function name(): string
    {
        return 'job.status_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'previous_status' => Field::oneOf(...JobStatus::cases()),
            'status' => Field::oneOf(...JobStatus::cases()),
            'overridden' => Field::boolean(),
            'close_reason' => Field::oneOf(...CloseReason::cases())->nullable(),
        ];
    }
}
