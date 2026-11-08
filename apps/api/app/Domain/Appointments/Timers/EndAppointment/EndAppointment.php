<?php

namespace App\Domain\Appointments\Timers\EndAppointment;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentEnded;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\AppointmentState;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Domluvený termín skončil (#229): 10 minut po konci jeho poslední části zapíše událost
 * `appointment.ended` a další časovač nenaplánuje. Stav termínu nemění. Termín, který se
 * mezitím zrušil nebo nahradil, časovač nemá: změna stavu ho přeplánuje.
 */
final readonly class EndAppointment implements Timer
{
    public const string NAME = 'end_appointment';

    private const int MINUTES_AFTER_END = 10;

    public function name(): string
    {
        return self::NAME;
    }

    public function startsIn(): AppointmentState
    {
        return AppointmentState::Agreed;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        $ends = array_map(fn (TimeRange $part) => $part->end, $appointment->parts());

        return ($ends === [] ? CarbonImmutable::now() : max($ends))->addMinutes(self::MINUTES_AFTER_END);
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        AppointmentRecords::schedule($appointment, null);
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        $context->record(AppointmentEnded::class, $appointment->id, ['job_id' => $appointment->job_id]);
    }
}
