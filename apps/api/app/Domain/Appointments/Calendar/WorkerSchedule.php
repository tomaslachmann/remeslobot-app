<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Kalendář člena, jak ho čte parťák řemeslníkovi (#219): části termínů se zákazníkem a zakázkou,
 * ve firmě z `CompanyContext::run()` (RLS). Tvar části termínu je mezikrok pro bloky dne, týdne,
 * měsíce i návštěv a ven jde jen přes `ScheduleSlots::forModel` a `forBlock`; časy s posunem pásma
 * firmy. Které části drží čas, říká {@see StoredAppointments}; tady se k nim jen dočte zakázka
 * a zákazník.
 */
final readonly class WorkerSchedule
{
    public function __construct(private StoredAppointments $appointments) {}

    /**
     * Části termínů člena, které zasahují do `$range` a drží čas (čekající i domluvené), v pořadí
     * začátku.
     *
     * @return list<array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, customer_short: string|null, job: string}>
     */
    public function between(string $workerUserId, TimeRange $range, Timezone $timezone): array
    {
        $days = $this->appointments->occupying($workerUserId, $range);
        $details = $this->details(array_values(array_unique(array_map(fn (AppointmentDay $day) => $day->appointment_id, $days))));

        return array_map(fn (AppointmentDay $day) => self::part($day->appointment_id, $day->during(), $details, $timezone), $days);
    }

    /**
     * Domluvené části termínů člena u zákazníka `$personId`, které skončily před `$before`, od
     * nejnovější; nejvýš `$limit`.
     *
     * @return list<array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, customer_short: string|null, job: string}>
     */
    public function visits(string $workerUserId, string $personId, CarbonImmutable $before, Timezone $timezone, int $limit): array
    {
        $days = array_values(AppointmentDay::query()
            ->where('worker_user_id', $workerUserId)
            ->where('state', AppointmentState::Agreed->value)
            ->whereRaw('upper(during) <= ?', [$before])
            ->whereIn('appointment_id', DB::table('appointments as a')->join('jobs as j', 'j.id', '=', 'a.job_id')->where('j.customer_person_id', $personId)->select('a.id'))
            ->orderByRaw('lower(during) desc')->limit($limit)->get()->all());
        $details = $this->details(array_values(array_unique(array_map(fn (AppointmentDay $day) => $day->appointment_id, $days))));

        return array_map(fn (AppointmentDay $day) => self::part($day->appointment_id, $day->during(), $details, $timezone), $days);
    }

    /**
     * Druh, stav, zakázka a zákazník termínů podle ID.
     *
     * @param  list<string>  $ids
     * @return array<string, \stdClass>
     */
    private function details(array $ids): array
    {
        /** @var array<string, \stdClass> */
        return DB::table('appointments as a')
            ->join('jobs as j', 'j.id', '=', 'a.job_id')
            ->leftJoin('persons as p', 'p.id', '=', 'j.customer_person_id')
            ->whereIn('a.id', $ids)
            ->get(['a.id', 'a.kind', 'a.state', 'j.title', 'p.display_name', 'p.short_name'])
            ->keyBy('id')->all();
    }

    /**
     * @param  array<string, \stdClass>  $details
     * @return array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, customer_short: string|null, job: string}
     */
    private static function part(string $id, TimeRange $during, array $details, Timezone $timezone): array
    {
        $row = $details[$id] ?? throw new UnexpectedValueException("Termín {$id} bez zakázky.");
        $text = fn (mixed $value): string => is_string($value) ? $value : throw new UnexpectedValueException('Část termínu bez povinného údaje.');
        $time = fn (CarbonImmutable $at): string => $at->setTimezone($timezone->name)->format(DATE_ATOM);

        return [
            'appointment_id' => $id,
            'start' => $time($during->start),
            'end' => $time($during->end),
            'kind' => $text($row->kind ?? null),
            'state' => $text($row->state ?? null),
            'customer' => is_string($row->display_name ?? null) ? $row->display_name : null,
            'customer_short' => is_string($row->short_name ?? null) ? $row->short_name : null,
            'job' => $text($row->title ?? null),
        ];
    }
}
