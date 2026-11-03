<?php

namespace App\Domain\Appointments\Timers;

use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Calendar\AppointmentState;
use App\Support\Registry\NamedRegistry;

/**
 * Registr časovačů termínu (pod {@see AppointmentsServiceProvider::TIMERS}).
 *
 * @extends NamedRegistry<Timer>
 */
final class AppointmentTimers extends NamedRegistry
{
    /** Časovač, který začíná při vstupu do stavu; `null` = stav žádný nemá. */
    public function startingIn(AppointmentState $state): ?Timer
    {
        foreach ($this->all() as $timer) {
            if ($timer->startsIn() === $state) {
                return $timer;
            }
        }

        return null;
    }

    protected function kind(): string
    {
        return 'Časovač termínu';
    }

    protected function type(): string
    {
        return Timer::class;
    }
}
