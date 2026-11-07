<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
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
        $horizon = $this->horizon($workerUserId, CarbonImmutable::now());
        if ($horizon === null) {
            return [];
        }
        $snapshot = $this->calendar->snapshot($workerUserId, $horizon);
        if ($snapshot instanceof CalendarNotConfigured) {
            return [];
        }
        $minutes = $this->kinds->of($kind)->offeredMinutes($snapshot) ?? (int) $first->start->diffInMinutes($first->end);

        return $this->firstPerDay($snapshot->timezone, $this->availability->slots($snapshot, $horizon), $horizon->start, $minutes, $count);
    }

    /**
     * Volná zaměření člena pro scénář, se stejnou lhůtou a stejnými zdroji jako při výběru jiného
     * času. Dva termíny jako ve vizi (vize-v4: „nabídne dva termíny jen z kalendáře“). Když
     * spočítat nejdou (viz výše), je výsledek prázdný a bez dne návratu.
     *
     * @return array{list<TimeRange>, LocalDate|null} časy a den návratu, když je člen právě pryč
     */
    public function surveys(string $workerUserId, CarbonImmutable $now, int $count = 2): array
    {
        $horizon = $this->horizon($workerUserId, $now);
        if ($horizon === null) {
            return [[], null];
        }
        // Snímek musí vidět i nepřítomnost, která skončí před lhůtou.
        $snapshot = $this->calendar->snapshot($workerUserId, new TimeRange($now, $horizon->end));
        if ($snapshot instanceof CalendarNotConfigured) {
            return [[], null];
        }

        $minutes = $this->kinds->of(AppointmentKind::Survey)->offeredMinutes($snapshot);

        return [
            $minutes === null ? [] : $this->firstPerDay($snapshot->timezone, $this->availability->slots($snapshot, $horizon), $horizon->start, $minutes, $count),
            $snapshot->returnDate($snapshot->timezone->localDate($now)),
        ];
    }

    /** Od lhůty na dva týdny dopředu; `null`, když člen ani kalendář nejsou k dispozici. */
    private function horizon(string $workerUserId, CarbonImmutable $now): ?TimeRange
    {
        if (! $this->calendar->connected() || Membership::activeFor($workerUserId) === null) {
            return null;
        }
        try {
            $from = $this->deadline->after($now);
        } catch (Rejection) {
            return null;
        }

        return new TimeRange($from, $from->addDays(self::HORIZON_DAYS));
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
