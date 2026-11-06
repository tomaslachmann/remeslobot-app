<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Company\Membership;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jiné volné časy pro termín, který prohrál srážku (rozhodnutí zakladatele 3 v #27), a odkud
 * parťák s povolením oblasti bere jiný čas, který navrhne za řemeslníka (zakladatel 3. 11. 2026
 * k PR #348): první volné místo v každém volném okně člena (#26), nejvýš jedno za den, od lhůty,
 * kterou by mělo nové podržení teď (parťák nenabízí čas před lhůtou, rozhodnutí 2), na dva týdny
 * dopředu. Volná okna počítají s čekajícími i domluvenými termíny, takže sporný čas mezi nimi
 * není. Délka je délka zaměření, u práce délka první části. Výběr časů (první místo v okně, nejvýš
 * jeden za den, dva týdny) je moje rozhodnutí (implementace).
 *
 * TODO(#143): vybírat podle vzdálenosti od domu a od ostatních zakázek toho dne (dojezdy), ne jen
 * první volné místo v okně; zakladatel: „i podle vzdálenosti od domu/ostatbivh zakazek atd, proste
 * idealni asistent“.
 *
 * Jiné časy jsou jen návrh v otázce: když je spočítat nejde (člen už není aktivní, kalendář
 * není nastavený nebo nemá napojené zdroje), otázka je nemá. Konzument kvůli nim neselže.
 */
final readonly class AlternativeSlots
{
    private const int HORIZON_DAYS = 14;

    public function __construct(
        private CompanyCalendar $calendar,
        private Availability $availability,
        private AppointmentKinds $kinds,
        private HoldDeadline $deadline,
    ) {}

    /** @return list<TimeRange> */
    public function for(Appointment $appointment, int $count = 2): array
    {
        $first = $appointment->days()->firstOrFail()->during();

        return $this->of($appointment->worker_user_id, $appointment->kind, $first, $count);
    }

    /**
     * Volné časy člena `$workerUserId` pro termín druhu `$kind`, jehož první část je `$first`:
     * i pro čas, který podržet nešel (nástroj podržení je vrátí modelu, #345).
     *
     * @return list<TimeRange>
     */
    public function of(string $workerUserId, AppointmentKind $kind, TimeRange $first, int $count = 2): array
    {
        return $this->plan($workerUserId, $kind, CarbonImmutable::now(), $count, $first)[0];
    }

    /**
     * Volná zaměření pro scénář, se stejnou lhůtou a stejnými zdroji jako při výběru jiného času.
     *
     * @return array{list<TimeRange>, LocalDate|null} časy a případný den návratu z probíhající nepřítomnosti
     */
    public function surveys(string $workerUserId, CarbonImmutable $now, int $count = 3): array
    {
        [$slots, $snapshot] = $this->plan($workerUserId, AppointmentKind::Survey, $now, $count);
        if ($snapshot === null) {
            return [$slots, null];
        }

        $today = $snapshot->timezone->localDate($now);
        $return = $today;
        $absences = $snapshot->absences;
        usort($absences, fn (Absence $a, Absence $b) => $a->firstDay->compare($b->firstDay));
        foreach ($absences as $absence) {
            if ($absence->includes($return)) {
                $return = $absence->returnDate;
            }
        }

        return [$slots, $return === $today ? null : $return];
    }

    /** @return array{list<TimeRange>, CalendarSnapshot|null} */
    private function plan(string $workerUserId, AppointmentKind $kind, CarbonImmutable $now, int $count, ?TimeRange $first = null): array
    {
        if (! $this->calendar->connected() || Membership::activeFor($workerUserId) === null) {
            return [[], null];
        }
        try {
            $from = $this->deadline->after($now);
        } catch (Rejection) {
            return [[], null];
        }
        $range = new TimeRange($from, $from->addDays(self::HORIZON_DAYS));
        // Snímek pro scénář musí vidět i nepřítomnost, která skončí před lhůtou.
        $snapshot = $this->calendar->snapshot($workerUserId, $first === null ? new TimeRange($now, $range->end) : $range);
        if ($snapshot instanceof CalendarNotConfigured) {
            return [[], null];
        }
        $minutes = $this->kinds->of($kind)->offeredMinutes($snapshot);
        if ($minutes === null) {
            $minutes = $first === null ? throw new \LogicException('Zaměření nemá nastavenou délku.') : (int) $first->start->diffInMinutes($first->end);
        }

        return [$this->firstPerDay($snapshot->timezone, $this->availability->slots($snapshot, $range), $from, $minutes, $count), $snapshot];
    }

    /**
     * @param  list<TimeRange>  $windows
     * @return list<TimeRange>
     */
    private function firstPerDay(Timezone $timezone, array $windows, CarbonImmutable $from, int $minutes, int $count): array
    {
        $slots = [];
        $days = [];

        foreach ($windows as $window) {
            $start = max($window->start, $from);
            $end = $start->addMinutes($minutes);
            $day = (string) $timezone->localDate($start);
            if ($end > $window->end || isset($days[$day])) {
                continue;
            }
            $slots[] = new TimeRange($start, $end);
            $days[$day] = true;
            if (count($slots) === $count) {
                break;
            }
        }

        return $slots;
    }
}
