<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Illuminate\Contracts\Container\Container;

/** Sestaví snímek člena z nastavení a povinných zdrojů; důvody obsazení nečte. */
final readonly class CompanyCalendar
{
    public function __construct(private Container $container) {}

    public function snapshot(string $workerUserId, TimeRange $range): CalendarSnapshot|CalendarNotConfigured
    {
        $company = Company::query()->findOrFail(CompanyContext::active());
        $member = Membership::query()->where('user_id', $workerUserId)->where('state', MembershipState::Active->value)->firstOrFail();
        $settings = CalendarSettings::query()->first();
        if ($settings === null) {
            return new CalendarNotConfigured;
        }
        $override = CalendarMemberWorkingHours::query()->where('membership_id', $member->id)->first();
        $appointments = $this->container->make(AppointmentSource::class)->forWorker($workerUserId, $range);
        $busy = $this->container->make(BusyTimeSource::class)->forWorker($workerUserId, $range);
        $absences = $this->container->make(AbsenceSource::class)->forWorker($workerUserId, $range);

        return new CalendarSnapshot($workerUserId, $company->timezone, $override === null ? $settings->working_hours : $override->working_hours, $settings->survey_minutes, $appointments, $busy, $absences);
    }
}
