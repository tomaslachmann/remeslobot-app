<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Timers\AppointmentTimers;
use Carbon\CarbonImmutable;

/**
 * Provede časovač termínu, na který přišla řada (`appointments:timers`). Termín, který mezitím
 * změnil stav nebo časovač, nechá být, takže každý časovač proběhne nejvýš jednou.
 */
final readonly class RunAppointmentTimer implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $appointmentId,
        public string $timer,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function handle(ActionContext $context): array
    {
        $appointment = LockedAggregate::find(Appointment::class, $this->appointmentId);
        $due = $appointment->timer === $this->timer && $appointment->timer_at !== null && $appointment->timer_at <= CarbonImmutable::now();

        if (! $due) {
            return ['appointment_id' => $appointment->id, 'applied' => null];
        }
        app(AppointmentTimers::class)->get($this->timer)->fire($context, $appointment);

        return ['appointment_id' => $appointment->id, 'applied' => $this->timer, 'state' => $appointment->state->value];
    }
}
