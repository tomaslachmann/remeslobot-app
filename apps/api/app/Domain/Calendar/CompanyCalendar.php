<?php

namespace App\Domain\Calendar;

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/** Sestaví snímek z uloženého nastavení aktuální firmy a dodaných záznamů. */
final class CompanyCalendar
{
    /**
     * @param  list<Appointment>  $appointments
     * @param  list<TimeRange>  $busyTimes
     * @param  list<Absence>  $absences
     */
    public function snapshot(array $appointments, array $busyTimes, array $absences): CalendarSnapshot
    {
        $company = Company::query()->findOrFail(CompanyContext::active());
        $settings = CalendarSettings::query()->firstOrFail();

        return new CalendarSnapshot($company->timezone, $settings->working_hours, $settings->survey_minutes, $appointments, $busyTimes, $absences);
    }
}
