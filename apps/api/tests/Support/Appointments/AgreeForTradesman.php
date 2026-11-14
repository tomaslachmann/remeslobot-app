<?php

namespace Tests\Support\Appointments;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Side;

/**
 * Hypotetická další cesta do domluveného termínu (#753), jen pro test: domluví termín za stranu
 * řemeslníka, aniž by se zeptala strany aktéra, jako by ji přidal budoucí přesun nebo časovač.
 * Pevná hranice ji nezná; zastavit ji musí jediný bod hranice v přechodu do domluveného.
 */
final readonly class AgreeForTradesman implements Action, ConfirmUntilGranted
{
    public function __construct(public string $appointmentId) {}

    public function handle(ActionContext $context): array
    {
        $appointment = LockedAggregate::find(Appointment::class, $this->appointmentId);

        return AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Confirm, $appointment->state, Side::Tradesman));
    }
}
