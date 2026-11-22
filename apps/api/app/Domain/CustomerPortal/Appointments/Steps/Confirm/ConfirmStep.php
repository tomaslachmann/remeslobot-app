<?php

namespace App\Domain\CustomerPortal\Appointments\Steps\Confirm;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStep;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStepInput;

/** Potvrdí termín, který navrhl řemeslník. */
final readonly class ConfirmStep implements PortalStep
{
    public function __construct(private Appointments $appointments) {}

    public function name(): string
    {
        return 'confirm';
    }

    public function run(Actor $actor, Appointment $appointment, PortalStepInput $input): Result
    {
        return $this->appointments->confirm($actor, $appointment->id, $input->key, $input->version);
    }
}
