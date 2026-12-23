<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Str;

/**
 * Ke každému volnému oknu najde termíny člena téhož místního dne, mezi kterými okno leží: poslední,
 * který končí před oknem, a první, který začíná po něm. Bere čekající i domluvené termíny jako
 * kalendář (#26). Mezi termínem a oknem může být i jiné obsazení: cesta přímo od termínu je i tak
 * nejkratší možná, takže dřív člen na místě být nemůže. K oknu přidá i úsek dne, ve kterém člen
 * vyjíždí z výchozího místa a vrací se do něj ({@see WindowLegs}).
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího (RLS); síť nevolá.
 */
final readonly class DayNeighbours
{
    public function __construct(private StoredAppointments $appointments) {}

    /**
     * Nabídky, které čekají na odpověď zákazníka `$personId`: když si řekne o jiný čas, od nich ani k nim se nepojede,
     * proto při hledání času pro něj nejsou sousedé. Jediná definice pro volná okna, podržení i ověření okna (#143).
     *
     * @return list<string>
     */
    public static function ownOffers(?string $personId): array
    {
        /** @var list<string> */
        return $personId === null || ! Str::isUuid($personId) ? [] : Appointment::query()->where('state', AppointmentState::AwaitingCustomer->value)
            ->whereIn('job_id', Job::query()->where('customer_person_id', $personId)->select('id'))->pluck('id')->all();
    }

    /**
     * Podržení zákazníka `$personId`, která čekají na řemeslníka, každé se svým původním termínem. V tahu, kde Bára jedno
     * z nich přesouvá, se od něj ani k němu nepojede (`list_free_slots`, `suggest_other_time`), jinak soused je.
     *
     * @return list<list<string>>
     */
    public static function ownHolds(?string $personId): array
    {
        return $personId === null || ! Str::isUuid($personId) ? [] : array_values(Appointment::query()->where('state', AppointmentState::AwaitingTradesman->value)
            ->whereIn('job_id', Job::query()->where('customer_person_id', $personId)->select('id'))->get()->map(fn (Appointment $hold): array => $hold->ownTimeIds())->all());
    }

    /**
     * @param  list<TimeRange>  $windows  v pořadí začátku
     * @param  list<string>  $except  termíny, které nejsou sousedé ({@see self::ownOffers()})
     * @return list<WindowLegs> pro každé okno ve stejném pořadí
     */
    public function of(string $workerUserId, array $windows, Timezone $timezone, array $except): array
    {
        if ($windows === []) {
            return [];
        }
        $except = array_map(strtolower(...), $except);
        $period = $timezone->days($timezone->localDate($windows[0]->start), $timezone->localDate($windows[count($windows) - 1]->start));
        $parts = array_values(array_filter(
            $this->appointments->occupying($workerUserId, $period),
            fn (AppointmentDay $part) => ! in_array($part->appointment_id, $except, true),
        ));
        $jobs = AppointmentJob::ofAppointments(array_values(array_unique(array_map(fn (AppointmentDay $part) => $part->appointment_id, $parts))));
        $neighbour = fn (?AppointmentDay $part, bool $leaving): ?TravelNeighbour => $part === null
            ? null
            : new TravelNeighbour($leaving ? $part->ends_at : $part->starts_at, ($jobs[$part->appointment_id] ?? null)?->site()?->placeId);

        $days = [];
        foreach ($windows as $window) {
            $day = (string) $timezone->localDate($window->start);
            $days[$day] = new TimeRange(min($days[$day]->start ?? $window->start, $window->start), max($days[$day]->end ?? $window->end, $window->end));
        }

        $legs = [];
        foreach ($windows as $window) {
            $day = (string) $timezone->localDate($window->start);
            $sameDay = array_filter($parts, fn (AppointmentDay $part) => (string) $timezone->localDate($part->starts_at) === $day);
            $before = array_filter($sameDay, fn (AppointmentDay $part) => $part->ends_at <= $window->start);
            $after = array_filter($sameDay, fn (AppointmentDay $part) => $part->starts_at >= $window->end);
            // Části jsou v pořadí začátku; poslední končící před oknem se hledá podle konce.
            usort($before, fn (AppointmentDay $a, AppointmentDay $b) => $a->ends_at <=> $b->ends_at);
            $legs[] = new WindowLegs($window, $neighbour(array_pop($before), true), $neighbour(array_shift($after), false), $days[$day]);
        }

        return $legs;
    }
}
