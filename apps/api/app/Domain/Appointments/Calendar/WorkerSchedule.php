<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kalendář člena, jak ho čte parťák řemeslníkovi (#219): části termínů se zákazníkem a zakázkou,
 * ve firmě z `CompanyContext::run()` (RLS). Tvar části termínu ({@see AppointmentParts}) je
 * mezikrok pro bloky dne, týdne, měsíce i návštěv a ven jde jen přes `ScheduleSlots::forModel`
 * a `forBlock`; časy s posunem pásma firmy. Které části drží čas, říká {@see StoredAppointments}.
 *
 * @phpstan-import-type CalendarPart from AppointmentParts
 */
final readonly class WorkerSchedule
{
    public function __construct(private StoredAppointments $appointments, private AppointmentParts $parts, private PastVisits $visits) {}

    /**
     * Části termínů člena, které zasahují do `$range` a drží čas (čekající i domluvené), v pořadí
     * začátku.
     *
     * @return list<CalendarPart>
     */
    public function between(string $workerUserId, TimeRange $range, Timezone $timezone): array
    {
        return $this->parts->ofDays($this->appointments->occupying($workerUserId, $range), $timezone);
    }

    /**
     * Domluvené části termínů člena u zákazníka `$personId`, které skončily před `$before`, od
     * nejnovější; nejvýš `$limit`. Co je návštěva a čí je, říká {@see PastVisits}.
     *
     * @return list<CalendarPart>
     */
    public function visits(string $workerUserId, string $personId, CarbonImmutable $before, Timezone $timezone, int $limit): array
    {
        $days = array_values($this->visitParts($workerUserId, $personId, $before)->orderByRaw('lower(during) desc')->limit($limit)->get()->all());

        return $this->parts->ofDays($days, $timezone);
    }

    /**
     * Kolik částí termínů {@see self::visits()} má celkem, bez stropu: blok návštěv ukazuje jen
     * nejnovější a počet nesmí lhát (#602).
     */
    public function visitCount(string $workerUserId, string $personId, CarbonImmutable $before): int
    {
        return $this->visitParts($workerUserId, $personId, $before)->count();
    }

    /**
     * Proběhlé části domluvených termínů člena u zákazníka; jediné místo, které říká, co blok návštěv počítá a ukazuje.
     *
     * @return Builder<AppointmentDay>
     */
    private function visitParts(string $workerUserId, string $personId, CarbonImmutable $before): Builder
    {
        $ofCustomer = $this->visits->narrow($this->visits->of($workerUserId, $before), $before, $personId)->select('appointments.id');

        return $this->visits->parts($before)->whereIn('appointment_id', $ofCustomer);
    }
}
