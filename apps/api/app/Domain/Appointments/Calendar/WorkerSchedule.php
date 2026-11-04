<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Calendar\AppointmentState;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Kalendář člena, jak ho čte parťák řemeslníkovi (#219): části termínů se zákazníkem a zakázkou,
 * ve firmě z `CompanyContext::run()` (RLS). Jediný tvar části termínu pro bloky dne, týdne,
 * měsíce i návštěv; časy s posunem pásma firmy.
 */
final readonly class WorkerSchedule
{
    /**
     * Části termínů člena, které zasahují do `$range` a drží čas (čekající i domluvené), v pořadí
     * začátku.
     *
     * @return list<array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, job: string}>
     */
    public function between(string $workerUserId, TimeRange $range, Timezone $timezone): array
    {
        $states = array_column(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => $state->occupiesTime()), 'value');

        return $this->parts($this->query($workerUserId)
            ->whereRaw("d.during && tstzrange(?, ?, '[)')", [$range->start, $range->end])
            ->whereIn('a.state', $states)
            ->orderByRaw('lower(d.during)'), $timezone);
    }

    /**
     * Domluvené části termínů člena u zákazníka `$personId`, které skončily před `$before`, od
     * nejnovější; nejvýš `$limit`.
     *
     * @return list<array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, job: string}>
     */
    public function visits(string $workerUserId, string $personId, CarbonImmutable $before, Timezone $timezone, int $limit): array
    {
        return $this->parts($this->query($workerUserId)
            ->where('j.customer_person_id', $personId)
            ->where('a.state', AppointmentState::Agreed->value)
            ->whereRaw('upper(d.during) <= ?', [$before])
            ->orderByRaw('lower(d.during) desc')
            ->limit($limit), $timezone);
    }

    private function query(string $workerUserId): Builder
    {
        return DB::table('appointment_days as d')
            ->join('appointments as a', 'a.id', '=', 'd.appointment_id')
            ->join('jobs as j', 'j.id', '=', 'a.job_id')
            ->leftJoin('persons as p', 'p.id', '=', 'j.customer_person_id')
            ->where('d.worker_user_id', $workerUserId)
            ->select(['a.id', 'a.kind', 'a.state', 'j.title', 'p.display_name'])
            ->selectRaw('lower(d.during) as starts_at, upper(d.during) as ends_at');
    }

    /**
     * @return list<array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, job: string}>
     */
    private function parts(Builder $query, Timezone $timezone): array
    {
        $text = fn (mixed $value): string => is_string($value) ? $value : throw new \UnexpectedValueException('Část termínu bez povinného údaje.');
        $time = fn (mixed $value): string => CarbonImmutable::parse($text($value))->setTimezone($timezone->name)->format(DATE_ATOM);

        return array_values($query->get()->map(fn (object $row) => [
            'appointment_id' => $text($row->id),
            'start' => $time($row->starts_at),
            'end' => $time($row->ends_at),
            'kind' => $text($row->kind),
            'state' => $text($row->state),
            'customer' => is_string($row->display_name) ? $row->display_name : null,
            'job' => $text($row->title),
        ])->all());
    }
}
