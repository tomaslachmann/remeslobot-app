<?php

namespace App\Domain\Proposals\Commands\DeclineAppointment;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\DeclineAppointment;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;

/** Řemeslník přijal návrh řešení srážky s jeho nabídkou: pozdější podržení odmítne za něj. */
final readonly class DeclineAppointmentCommand extends AppointmentCommand
{
    public function name(): string
    {
        return 'decline_appointment';
    }

    protected function action(string $appointmentId, int $version): Action
    {
        return new DeclineAppointment($appointmentId, $version);
    }
}
