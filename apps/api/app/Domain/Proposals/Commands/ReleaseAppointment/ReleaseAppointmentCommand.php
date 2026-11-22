<?php

namespace App\Domain\Proposals\Commands\ReleaseAppointment;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\ChainableCommand;

/** Řemeslník odpověděl „Uvolnit“ na otázku po lhůtě: termín čekající na zákazníka se uvolní. */
final readonly class ReleaseAppointmentCommand extends AppointmentCommand implements ChainableCommand
{
    public function name(): string
    {
        return 'release_appointment';
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new ReleaseAppointment($appointmentId, $version);
    }
}
