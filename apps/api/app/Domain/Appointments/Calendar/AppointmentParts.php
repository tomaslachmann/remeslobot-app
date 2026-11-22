<?php

namespace App\Domain\Appointments\Calendar;

use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Tvar části termínu se zákazníkem a zakázkou, ve firmě z `CompanyContext::run()` (RLS): jediné
 * místo, které ho čte a skládá. Časy jsou s posunem pásma firmy.
 *
 * @phpstan-type AppointmentPart array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, customer_short: string|null, job: string}
 * @phpstan-type CalendarPart array{appointment_id: string, start: string, end: string, kind: string, state: string, customer: string|null, customer_short: string|null, job: string, person_id: string|null, initial: string|null, place: string|null}
 */
final readonly class AppointmentParts
{
    /**
     * Každá část zvlášť, v pořadí `$days`; pro kalendář. Navíc nese, čí termín je (`person_id` zákazníka
     * a jeho iniciálu od modelu, podle nich má člověk v kalendáři barvu a avatar, #602) a místo realizace
     * zakázky (`place`, text adresy, jak ho řekl zákazník nebo zapsal řemeslník).
     *
     * @param  list<AppointmentDay>  $days
     * @return list<CalendarPart>
     */
    public function ofDays(array $days, Timezone $timezone): array
    {
        $details = $this->details(array_values(array_unique(array_map(fn (AppointmentDay $day) => $day->appointment_id, $days))));
        $text = fn (mixed $value): ?string => is_string($value) ? $value : null;

        return array_map(function (AppointmentDay $day) use ($details, $timezone, $text): array {
            $part = self::part($day->appointment_id, $day->during(), $details, $timezone);
            $row = $details[$day->appointment_id];

            return [...$part, 'person_id' => $text($row->person_id ?? null), 'initial' => $text($row->initial ?? null), 'place' => $text($row->job_site_address ?? null)];
        }, $days);
    }

    /**
     * Celé termíny: jedna položka na termín, od začátku první části do konce poslední. Části jdou
     * po sobě bez překryvu ({@see AppointmentTimes}). Termín,
     * který ve firmě není, ve výsledku chybí.
     *
     * @param  list<string>  $ids  malými písmeny, jak je vrací databáze
     * @return array<string, AppointmentPart> podle ID termínu
     */
    public function ofAppointments(array $ids, Timezone $timezone): array
    {
        /** @var array<string, TimeRange> $spans */
        $spans = [];
        foreach (AppointmentDay::query()->whereIn('appointment_id', $ids)->orderByRaw('lower(during)')->get() as $day) {
            $id = $day->appointment_id;
            $spans[$id] = new TimeRange(($spans[$id] ?? $day->during())->start, $day->ends_at);
        }
        $details = $this->details(array_keys($spans));
        $parts = [];
        foreach (array_intersect_key($spans, $details) as $id => $span) {
            $parts[$id] = self::part($id, $span, $details, $timezone);
        }

        return $parts;
    }

    /**
     * Druh, stav, zakázka s místem realizace a zákazník termínů podle ID.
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
            ->get(['a.id', 'a.kind', 'a.state', 'j.title', 'j.job_site_address', 'p.id as person_id', 'p.display_name', 'p.short_name', 'p.initial'])
            ->keyBy('id')->all();
    }

    /**
     * @param  array<string, \stdClass>  $details
     * @return AppointmentPart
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
