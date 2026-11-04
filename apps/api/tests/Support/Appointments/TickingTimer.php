<?php

namespace Tests\Support\Appointments;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Timers\AppointmentTimers;
use Carbon\CarbonImmutable;

/** Spustí časovač v akci nad zamčeným termínem a od prvního čtení posouvá hodiny. */
final readonly class TickingTimer implements Action, ConfirmUntilGranted
{
    public function __construct(public string $appointmentId, public string $timer, public CarbonImmutable $boundary) {}

    public function handle(ActionContext $context): array
    {
        $appointment = LockedAggregate::find(Appointment::class, $this->appointmentId);
        $tick = $this->boundary->subSeconds(2);
        CarbonImmutable::setTestNow(function () use (&$tick) {
            return $tick = $tick->addSecond();
        });
        try {
            app(AppointmentTimers::class)->get($this->timer)->fire($context, $appointment);
        } finally {
            CarbonImmutable::setTestNow();
        }

        return [];
    }
}
