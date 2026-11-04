<?php

namespace Tests\Support\Appointments;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Timers\AppointmentTimers;
use Carbon\CarbonImmutable;
use Tests\Support\TickingClock;

/** Testuje samotné rozhodnutí časovače po zamčení, nenahrazuje RunAppointmentTimer ani jeho kontrolu splatnosti. */
final readonly class TickingTimer implements Action, ConfirmUntilGranted
{
    public function __construct(public string $appointmentId, public string $timer, public CarbonImmutable $boundary) {}

    public function handle(ActionContext $context): array
    {
        $appointment = LockedAggregate::find(Appointment::class, $this->appointmentId);
        TickingClock::immutable($this->boundary->subSeconds(2));
        try {
            app(AppointmentTimers::class)->get($this->timer)->fire($context, $appointment);
        } finally {
            TickingClock::reset();
        }

        return [];
    }
}
