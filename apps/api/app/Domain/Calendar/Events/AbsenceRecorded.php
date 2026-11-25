<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Řemeslník řekl, že je pryč celé dny (#314). Dny ani důvod do události nepatří, jsou jen v `absences`; důvod se neukládá. */
final class AbsenceRecorded implements EventType
{
    public function name(): string
    {
        return 'calendar.absence_recorded';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'absence';
    }

    public function payload(): array
    {
        return ['membership_id' => Field::id()];
    }
}
