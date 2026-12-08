<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\Appointments\Appointment;
use App\Domain\Calendar\AppointmentState;

/**
 * Termín, který drží čas (čeká na jednu ze stran, nebo je domluvený), je dohoda s původním zákazníkem.
 * Uvolněný a zrušený termín je historie a nic neblokuje. Domluvený termín po návštěvě zůstává `agreed`,
 * takže blokuje i proběhlý (vědomé rozhodnutí, #55).
 */
final class ActiveAppointmentBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'appointment_active';
    }

    public function blocks(string $jobId): bool
    {
        $states = array_values(array_map(
            fn (AppointmentState $state) => $state->value,
            array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()),
        ));

        return Appointment::ofJob($jobId)->whereIn('state', $states)->exists();
    }
}
