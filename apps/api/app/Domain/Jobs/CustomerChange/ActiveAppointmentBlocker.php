<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\Calendar\AppointmentState;
use Illuminate\Support\Facades\DB;

/**
 * Termín, který drží čas (čeká na jednu ze stran, nebo je domluvený), je dohoda s původním zákazníkem.
 * Uvolněný a zrušený termín je historie a nic neblokuje.
 */
final class ActiveAppointmentBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'appointment_active';
    }

    public function blocks(string $jobId): bool
    {
        $states = array_map(fn (AppointmentState $state) => $state->value, array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()));

        return DB::table('appointments')->where('job_id', $jobId)->whereIn('state', $states)->exists();
    }
}
