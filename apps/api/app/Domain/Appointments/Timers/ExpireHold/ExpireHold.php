<?php

namespace App\Domain\Appointments\Timers\ExpireHold;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\AppointmentState;
use Carbon\CarbonImmutable;

/** Řemeslník nepotvrdil do lhůty na potvrzení (`hold_expires_at`, {@see HoldDeadline}): termín se uvolní. */
final readonly class ExpireHold implements Timer
{
    public function name(): string
    {
        return 'expire_hold';
    }

    public function startsIn(): AppointmentState
    {
        return AppointmentState::AwaitingTradesman;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        return $appointment->hold_expires_at ?? CarbonImmutable::now();
    }

    /** @throws Rejection */
    public function fire(ActionContext $context, Appointment $appointment): void
    {
        AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Expire, $appointment->state, null));
    }
}
