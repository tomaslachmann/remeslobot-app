<?php

namespace App\Domain\Proposals\Commands\ConfirmAppointment;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\ChainableCommand;

/** Řemeslník přijal návrh řešení srážky: dřívější podržení potvrdí za něj. */
final readonly class ConfirmAppointmentCommand extends AppointmentCommand implements ChainableCommand
{
    public function name(): string
    {
        return 'confirm_appointment';
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new ConfirmAppointment($appointmentId, $version);
    }
}
