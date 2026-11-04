<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Internal\CalendarRecords;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Support\Time\LocalTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Contracts\Container\Container;

/**
 * Sestaví snímek člena z nastavení a povinných zdrojů; důvody obsazení nečte. Volající smí
 * dodat vlastní zdroj termínů (podržení počítá volná okna jen proti domluveným, #27).
 */
final readonly class CompanyCalendar
{
    public function __construct(private Container $container) {}

    /** Jsou napojené všechny povinné zdroje? Bez nich snímek sestavit nejde (obsazeno #311–#313, nepřítomnosti #314). */
    public function connected(): bool
    {
        foreach ([AppointmentSource::class, BusyTimeSource::class, AbsenceSource::class] as $source) {
            if (! $this->container->bound($source)) {
                return false;
            }
        }

        return true;
    }

    public function snapshot(string $workerUserId, TimeRange $range, ?AppointmentSource $appointments = null): CalendarSnapshot|CalendarNotConfigured
    {
        $company = CalendarRecords::company();
        $member = CalendarRecords::activeMember($workerUserId);
        $settings = CalendarSettings::query()->first();
        if ($settings === null) {
            return new CalendarNotConfigured;
        }
        $override = CalendarMemberWorkingHours::query()->where('membership_id', $member->id)->first();
        $coverage = self::coverage($company->timezone, $range);
        $appointments = ($appointments ?? $this->container->make(AppointmentSource::class))->forWorker($workerUserId, $coverage);
        $busy = $this->container->make(BusyTimeSource::class)->forMembership($member->id, $coverage);
        $absences = $this->container->make(AbsenceSource::class)->forMembership($member->id, $coverage);
        $week = $override === null ? $settings->working_hours : ($override->working_hours ?? $settings->working_hours);

        return new CalendarSnapshot($workerUserId, $company->timezone, $week, $settings->survey_minutes, $coverage, $appointments, $busy, $absences);
    }

    /** Zdroje pokryjí celé místní dny, aby bylo možné vrátit i celé okno přesahující dotaz. */
    private static function coverage(Timezone $timezone, TimeRange $range): TimeRange
    {
        $first = $timezone->localDate($range->start);
        $last = $timezone->localDate($range->end->subMicrosecond());
        [$start] = $timezone->day($first)->occurrences(LocalTime::fromString('00:00'));
        [, $end] = $timezone->day($last)->endOccurrences(LocalTime::fromString('24:00'));

        return new TimeRange($start, $end);
    }
}
