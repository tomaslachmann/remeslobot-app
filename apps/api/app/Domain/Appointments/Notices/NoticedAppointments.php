<?php

namespace App\Domain\Appointments\Notices;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Company\Company;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/** Kdo a na kdy: termín, jak ho řekne oznámení řemeslníkovi (#708). Čte ve firmě volajícího. */
final readonly class NoticedAppointments
{
    public function __construct(private AppointmentParts $parts) {}

    public function of(string $appointmentId): ?NoticedAppointment
    {
        $timezone = Company::current()->timezone;
        $part = $this->parts->ofAppointments([$appointmentId], $timezone)[$appointmentId] ?? null;

        if ($part === null) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::parse($part['start']), CarbonImmutable::parse($part['end']));
        [$firstDay, $lastDay] = $timezone->localDays($during);
        $reschedule = Appointment::query()->whereKey($appointmentId)->value('replaces_appointment_id') !== null;

        return new NoticedAppointment($part['customer'], SpokenTime::on($during->start, $timezone).($firstDay->compare($lastDay) === 0 ? '' : ' a další dny'), $during->start, $reschedule);
    }
}
