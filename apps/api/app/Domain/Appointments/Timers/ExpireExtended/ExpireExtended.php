<?php

namespace App\Domain\Appointments\Timers\ExpireExtended;

use App\Domain\Actions\ActionContext;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Timers\Timer;
use Carbon\CarbonImmutable;

/**
 * Zákazník nepotvrdil ani v prodloužené lhůtě: termín se uvolní sám (`unconfirmed`) a řemeslník
 * dostane oznámení; druhá otázka nepřijde (zakladatel 3. 11. 2026, bod 7). Naplánuje ho
 * prodloužení lhůty.
 */
final readonly class ExpireExtended implements Timer
{
    public const string NAME = 'expire_extended';

    public function name(): string
    {
        return self::NAME;
    }

    public function startsIn(): null
    {
        return null;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        return $appointment->hold_expires_at ?? CarbonImmutable::now();
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Expire, $appointment->state, null));
    }
}
