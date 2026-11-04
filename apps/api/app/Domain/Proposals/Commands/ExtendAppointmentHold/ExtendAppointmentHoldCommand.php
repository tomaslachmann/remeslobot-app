<?php

namespace App\Domain\Proposals\Commands\ExtendAppointmentHold;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\ExtendAppointmentHold;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;

/** Řemeslník odpověděl „Ještě počkat“ na otázku po lhůtě: lhůta se jednou prodlouží. */
final readonly class ExtendAppointmentHoldCommand extends AppointmentCommand
{
    public function name(): string
    {
        return 'extend_appointment_hold';
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new ExtendAppointmentHold($appointmentId, $version);
    }
}
