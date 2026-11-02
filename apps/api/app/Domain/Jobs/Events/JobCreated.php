<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Jobs\JobStatus;
use App\Domain\Rooms\Channels\Channels;

/**
 * Vznikla zakázka. Název, místo realizace ani jméno zákazníka v payloadu nejsou (ADR 0040);
 * v logu je jen ID zákazníka, stav a zdroj. Zdroj je jméno kanálu z registru {@see Channels},
 * nebo `manual`, takže nový kanál nevyžaduje změnu schématu události.
 */
final class JobCreated implements EventType
{
    public function __construct(private Channels $channels) {}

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
            'status' => Field::oneOf(...JobStatus::cases()),
            'source_channel' => Field::oneOf(...[...$this->channels->names(), 'manual']),
        ];
    }
}
