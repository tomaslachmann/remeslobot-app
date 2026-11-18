<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Calendar\Sources\AppointmentSource;
use App\Support\Time\TimeRange;

/**
 * Zdroj všech termínů, které drží čas (čekající i domluvené), bez termínů `$except`: volná okna, v nichž
 * termín, který se zákazníkovi právě nabízí, sám sebe neblokuje (#1184). Jediné místo té výjimky;
 * {@see AgreedAppointments} je totéž jen pro domluvené.
 */
final readonly class OccupyingAppointments implements AppointmentSource
{
    /** @param list<string> $except */
    public function __construct(
        private StoredAppointments $stored,
        private array $except,
    ) {}

    public function forWorker(string $workerUserId, TimeRange $range): array
    {
        return $this->stored->forWorkerExcept($workerUserId, $range, $this->except);
    }
}
