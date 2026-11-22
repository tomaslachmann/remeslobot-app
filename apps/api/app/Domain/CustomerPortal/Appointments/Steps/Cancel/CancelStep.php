<?php

namespace App\Domain\CustomerPortal\Appointments\Steps\Cancel;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments;
use App\Domain\CustomerPortal\Appointments\Steps\AppointmentStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;

/** Domluvený termín zruší, čekající žádost stáhne (automat, `Command::Cancel`). */
final readonly class CancelStep extends AppointmentStep
{
    public function __construct(private Appointments $appointments) {}

    public function name(): string
    {
        return 'cancel';
    }

    protected function runOn(Actor $actor, Appointment $appointment, PortalStepInput $input): Result
    {
        return $this->appointments->cancel($actor, $appointment->id, $input->key, $input->version);
    }
}
