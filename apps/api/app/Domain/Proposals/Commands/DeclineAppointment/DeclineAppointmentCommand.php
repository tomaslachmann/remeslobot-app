<?php

namespace App\Domain\Proposals\Commands\DeclineAppointment;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\DeclineAppointment;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;

/** Řemeslník odpověděl „Odmítnout“ na otázku k podržení: termín čekající na něj se uvolní. */
final readonly class DeclineAppointmentCommand extends AppointmentCommand
{
    public function name(): string
    {
        return 'decline_appointment';
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new DeclineAppointment($appointmentId, $version);
    }
}
