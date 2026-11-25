<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Řemeslník řekl, že je v nějaký čas obsazený (#313). Čas ani důvod do události nepatří, je jen v `busy_times` a důvod se neukládá. */
final class BusyTimeRecorded implements EventType
{
    public function name(): string
    {
        return 'calendar.busy_time_recorded';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'busy_time';
    }

    public function payload(): array
    {
        return ['membership_id' => Field::id()];
    }
}
