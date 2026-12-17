<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;

/**
 * Řemeslník řekl, že je pryč celé dny (#314). Dny ani důvod do události nepatří, jsou jen v `absences`; důvod se neukládá.
 * Je to podnět nad firmou (#1610): Bára od té chvíle ví, že je řemeslník pryč, a sama posoudí, co z toho plyne.
 */
final class AbsenceRecorded implements Cueing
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

    public function cueSubject(StoredEvent $event): CueSubject
    {
        return CueSubject::company($event->companyId);
    }
}
