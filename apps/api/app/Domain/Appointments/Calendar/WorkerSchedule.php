<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Kalendář člena, jak ho čte parťák řemeslníkovi (#219): části termínů se zákazníkem a zakázkou,
 * ve firmě z `CompanyContext::run()` (RLS). Tvar části termínu ({@see AppointmentParts}) je
 * mezikrok pro bloky dne, týdne, měsíce i návštěv a ven jde jen přes `ScheduleSlots::forModel`
 * a `forBlock`; časy s posunem pásma firmy. Které části drží čas, říká {@see StoredAppointments}.
 *
 * @phpstan-import-type AppointmentPart from AppointmentParts
 */
final readonly class WorkerSchedule
{
    public function __construct(private StoredAppointments $appointments, private AppointmentParts $parts) {}

    /**
     * Části termínů člena, které zasahují do `$range` a drží čas (čekající i domluvené), v pořadí
     * začátku.
     *
     * @return list<AppointmentPart>
     */
    public function between(string $workerUserId, TimeRange $range, Timezone $timezone): array
    {
        return $this->parts->ofDays($this->appointments->occupying($workerUserId, $range), $timezone);
    }

    /**
     * Domluvené části termínů člena u zákazníka `$personId`, které skončily před `$before`, od
     * nejnovější; nejvýš `$limit`.
     *
     * @return list<AppointmentPart>
     */
    public function visits(string $workerUserId, string $personId, CarbonImmutable $before, Timezone $timezone, int $limit): array
    {
        $days = array_values(AppointmentDay::query()
            ->where('worker_user_id', $workerUserId)
            ->where('state', AppointmentState::Agreed->value)
            ->whereRaw('upper(during) <= ?', [$before])
            ->whereIn('appointment_id', DB::table('appointments as a')->join('jobs as j', 'j.id', '=', 'a.job_id')->where('j.customer_person_id', $personId)->select('a.id'))
            ->orderByRaw('lower(during) desc')->limit($limit)->get()->all());

        return $this->parts->ofDays($days, $timezone);
    }
}
