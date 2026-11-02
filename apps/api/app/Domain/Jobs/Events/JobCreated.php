<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Jobs\JobSource;
use App\Domain\Jobs\JobStatus;

/**
 * Vznikla zakázka. Název, místo realizace ani jméno zákazníka v payloadu nejsou (ADR 0040);
 * v logu je jen ID zákazníka, stav, zdroj a místnost, pokud existovala.
 */
final class JobCreated implements EventType
{
    public function name(): string
    {
        return 'job.created';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'job';
    }

    public function payload(): array
    {
        return [
            'customer_person_id' => Field::id(),
            'room_id' => Field::id()->nullable(),
            'status' => Field::oneOf(...JobStatus::cases()),
            'source_channel' => Field::oneOf(...JobSource::cases()),
        ];
    }
}
