<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Calendar\AppointmentState;

/**
 * Podržení, která prohrála srážku s domluveným termínem: čekají na řemeslníka a překrývají jeho
 * čas, takže je už potvrdit nejde (zakladatel 3. 11. 2026, bod 8). Přesun téhož termínu mezi
 * ně nepatří, ten smí překrýt svůj původní. Nabídka řemeslníka (čeká na zákazníka) srážkou není
 * (review #185, S2); moje rozhodnutí (implementace) je, že se proto neuvolní.
 */
final readonly class LostHolds
{
    public function __construct(private StoredAppointments $appointments) {}

    /** @return list<string> */
    public function of(Appointment $winner): array
    {
        if ($winner->state !== AppointmentState::Agreed) {
            return [];
        }
        /** @var list<string> $reschedules */
        $reschedules = Appointment::query()->where('replaces_appointment_id', $winner->id)->pluck('id')->all();
        $ranges = array_values($winner->days()->get()->map(fn (AppointmentDay $day) => $day->during())->all());

        return $this->appointments->heldIn($winner->worker_user_id, $ranges, [$winner->id, ...$reschedules]);
    }
}
