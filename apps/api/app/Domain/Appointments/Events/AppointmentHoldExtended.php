<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Řemeslník odpověděl „Ještě počkat“: lhůta termínu čekajícího na zákazníka se jednou prodloužila
 * (zakladatel 3. 11. 2026, bod 7). Novou lhůtu nese termín (`hold_expires_at`).
 */
final class AppointmentHoldExtended implements Cueing, LinksAggregates, TransitionEvent
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.hold_extended';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()];
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        return ['job_id' => $appointment->job_id];
    }
}
