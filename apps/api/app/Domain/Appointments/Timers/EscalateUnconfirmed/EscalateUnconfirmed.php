<?php

namespace App\Domain\Appointments\Timers\EscalateUnconfirmed;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Timers\Timer;
use Carbon\CarbonImmutable;

/**
 * Zákazník nepotvrdil do lhůty: termín se neuvolní a zůstane držený, dokud řemeslník neodpoví
 * na otázku „Uvolnit, nebo ještě počkat?“ (rozhodnutí zakladatele 6). Otázku založí konzument
 * události `appointment.unconfirmed`. Další časovač už není.
 */
final readonly class EscalateUnconfirmed implements Timer
{
    public const string NAME = 'escalate_unconfirmed';

    public function name(): string
    {
        return self::NAME;
    }

    public function startsIn(): null
    {
        return null;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        return $appointment->hold_expires_at ?? CarbonImmutable::now();
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        $appointment->fill(['escalated_at' => CarbonImmutable::now()]);
        AppointmentRecords::schedule($appointment, null);
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        $context->record(AppointmentUnconfirmed::class, $appointment->id, ['job_id' => $appointment->job_id]);
    }
}
