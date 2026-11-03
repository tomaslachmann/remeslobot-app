<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Calendar\Sources\AppointmentSource;
use App\Support\Time\TimeRange;

/**
 * Zdroj jen domluvených termínů pro kontrolu času z kalendáře: čekající podržení se navzájem
 * neblokují (rozhodnutí zakladatele 3 v #27). Termíny `$except` (přesouvaný termín a jeho
 * původní) přesun neblokují.
 */
final readonly class AgreedAppointments implements AppointmentSource
{
    /** @param list<string> $except */
    public function __construct(
        private StoredAppointments $stored,
        private array $except,
    ) {}

    public function forWorker(string $workerUserId, TimeRange $range): array
    {
        return $this->stored->agreedFor($workerUserId, $range, $this->except);
    }
}
