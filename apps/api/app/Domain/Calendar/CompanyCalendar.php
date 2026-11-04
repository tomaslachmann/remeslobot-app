<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Internal\CalendarRecords;
use App\Domain\Calendar\Internal\UnknownAbsences;
use App\Domain\Calendar\Internal\UnknownBusyTime;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Contracts\Container\Container;

/**
 * Sestaví snímek člena z nastavení a povinných zdrojů; důvody obsazení nečte. Volající smí
 * dodat vlastní zdroj termínů (podržení počítá volná okna jen proti domluveným, #27).
 */
final readonly class CompanyCalendar
{
    /**
     * Soukromé zdroje člena podle jména: obsazeno (#311–#313) a nepřítomnosti (#314). Jména vidí řemeslník
     * v bloku volna (`unknown`) a výčet z nich má i kontrakt bloku.
     */
    public const array PRIVATE_SOURCES = ['busy_time' => BusyTimeSource::class, 'absence' => AbsenceSource::class];

    /** Prázdný zdroj místo nenapojeného, jen pro snímek {@see self::known()}. */
    private const array UNKNOWN = [BusyTimeSource::class => UnknownBusyTime::class, AbsenceSource::class => UnknownAbsences::class];

    public function __construct(private Container $container) {}

    /** Jsou napojené všechny povinné zdroje? Bez nich snímek sestavit nejde (obsazeno #311–#313, nepřítomnosti #314). */
    public function connected(): bool
    {
        return $this->container->bound(AppointmentSource::class) && $this->unknown() === [];
    }

    public function snapshot(string $workerUserId, TimeRange $range, ?AppointmentSource $appointments = null): CalendarSnapshot|CalendarNotConfigured
    {
        return $this->build($workerUserId, $range, $appointments, fn (string $source) => $this->container->make($source));
    }

    /**
     * Snímek z toho, co kalendář zná, pro řemeslníka samotného (blok volna, #219): nenapojené
     * soukromé zdroje vede mezi neznámými. Zákazníkovi se z něj čas nenabízí ({@see KnownSnapshot}).
     */
    public function known(string $workerUserId, TimeRange $range): KnownSnapshot|CalendarNotConfigured
    {
        $unknown = $this->unknown();
        $snapshot = $this->build($workerUserId, $range, null, fn (string $source) => $this->container->make($this->container->bound($source) ? $source : self::UNKNOWN[$source]));

        return $snapshot instanceof CalendarNotConfigured ? $snapshot : new KnownSnapshot($snapshot, $unknown);
    }

    /** @return list<string> jména soukromých zdrojů, které nejsou napojené */
    private function unknown(): array
    {
        return array_keys(array_filter(self::PRIVATE_SOURCES, fn (string $source) => ! $this->container->bound($source)));
    }

    /** @param  \Closure(class-string): mixed  $source  zdroj podle rozhraní */
    private function build(string $workerUserId, TimeRange $range, ?AppointmentSource $appointments, \Closure $source): CalendarSnapshot|CalendarNotConfigured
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
        /** @var BusyTimeSource $busySource */
        $busySource = $source(BusyTimeSource::class);
        /** @var AbsenceSource $absenceSource */
        $absenceSource = $source(AbsenceSource::class);
        $busy = $busySource->forMembership($member->id, $coverage);
        $absences = $absenceSource->forMembership($member->id, $coverage);
        $week = $override === null ? $settings->working_hours : ($override->working_hours ?? $settings->working_hours);

        return new CalendarSnapshot($workerUserId, $company->timezone, $week, $settings->survey_minutes, $coverage, $appointments, $busy, $absences);
    }

    /** Zdroje pokryjí celé místní dny, aby bylo možné vrátit i celé okno přesahující dotaz. */
    private static function coverage(Timezone $timezone, TimeRange $range): TimeRange
    {
        return $timezone->days($timezone->localDate($range->start), $timezone->localDate($range->end->subMicrosecond()));
    }
}
