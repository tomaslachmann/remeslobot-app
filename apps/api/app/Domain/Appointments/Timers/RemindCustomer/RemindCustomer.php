<?php

namespace App\Domain\Appointments\Timers\RemindCustomer;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentReminded;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\EscalateUnconfirmed\EscalateUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\AppointmentState;
use Carbon\CarbonImmutable;

/**
 * Jedna připomínka zákazníkovi ráno v den lhůty (3 hodiny před ní, tedy v 9:00), aby ji stihl
 * potvrdit (rozhodnutí zakladatele 6; čas připomínky je moje rozhodnutí (implementace)). Zprávu pošle konzument události `appointment.reminded`
 * přes odchozí zprávy jako zahájenou parťákem (`initiated_by = assistant`): tiché hodiny i zeď
 * 22:00–06:00 hlídá #36. Pak čeká lhůta.
 */
final readonly class RemindCustomer implements Timer
{
    private const int HOURS_BEFORE_DEADLINE = 3;

    public function name(): string
    {
        return 'remind_customer';
    }

    public function startsIn(): AppointmentState
    {
        return AppointmentState::AwaitingCustomer;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        return ($appointment->hold_expires_at ?? CarbonImmutable::now())->subHours(self::HOURS_BEFORE_DEADLINE);
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        $appointment->fill(['reminded_at' => CarbonImmutable::now()]);
        AppointmentRecords::schedule($appointment, app(AppointmentTimers::class)->get(EscalateUnconfirmed::NAME));
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        $context->record(AppointmentReminded::class, $appointment->id, ['job_id' => $appointment->job_id]);
    }
}
