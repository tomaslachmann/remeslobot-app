<?php

namespace App\Domain\CustomerPortal\Appointments\Steps\Move;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments;
use App\Domain\CustomerPortal\Appointments\Steps\AppointmentStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\StepRejection;

/** Přesun na jiný volný čas: nová žádost čeká na řemeslníka, domluvený původní platí dál (#27, rozhodnutí 4). */
final readonly class MoveStep extends AppointmentStep
{
    public function __construct(private Appointments $appointments) {}

    public function name(): string
    {
        return 'move';
    }

    protected function runOn(Actor $actor, Appointment $appointment, PortalStepInput $input): Result
    {
        return $input->during === null
            ? StepRejection::of(StepRejection::INVALID_TIMES, 'Přesun nenese čitelný čas.')
            : $this->appointments->propose($actor, $appointment->id, [$input->during], $input->key, $input->version);
    }
}
