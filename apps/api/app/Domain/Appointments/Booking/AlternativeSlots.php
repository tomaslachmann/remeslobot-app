<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\OccupyingAppointments;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Travel\ReachableTimes;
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
 * k PR #348): první volné místo v každém volném okně člena (#26), nejvýš jedno za den, od nejdřívějšího
 * začátku, který by nové podržení teď prošlo ({@see HoldDeadline::earliestStart()}), na dva týdny
 * dopředu. Volná okna počítají s čekajícími i domluvenými termíny, takže sporný čas mezi nimi
 * není. Délka je délka zaměření, u práce délka první části. Výběr časů (první místo v okně, nejvýš
 * jeden za den, dva týdny) je moje rozhodnutí (implementace).
 *
 * Cestu řemeslníka k zákazníkovi počítá nad okny `Appointments\Travel` (volá síť, tady se jen čte kalendář).
 * TODO(#143), díl 2: {@see self::surveys()}, {@see self::for()}, {@see self::instead()} a {@see self::of()} cestu zatím
 * neznají; převést na {@see ReachableTimes} u scénáře, omluvy se dvěma časy, řešení srážky, `suggest_other_time`,
 * `alternative_slots` a portálu. Scénář se skládá v transakci tahu, časy se pro něj musí spočítat před ní.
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
        private StoredAppointments $appointments,
    ) {}

    /** @return list<TimeRange> */
    public function for(Appointment $appointment, int $count = 2): array
    {
        $first = $appointment->days()->firstOrFail()->during();

        return $this->of($appointment->worker_user_id, $appointment->kind, $first, $count);
    }

    /**
     * Jiné volné časy místo termínu `$appointment`, který nevyšel (omluva a otázka řemeslníkovi, #231 část 4): jako
     * {@see self::for()}, jen bez času, který se kryje s termínem samým. Uvolněný termín čas neblokuje, a zákazníkovi
     * by se jinak nabídl zpátky čas, který právě nevyšel.
     *
     * @return list<TimeRange>
     */
    public function instead(Appointment $appointment, int $count = 2): array
    {
        $parts = $appointment->parts();
        $other = array_filter(
            $this->for($appointment, $count + count($parts)),
            fn (TimeRange $slot): bool => array_filter($parts, fn (TimeRange $part): bool => $part->intersection($slot) !== null) === [],
        );

        return array_slice(array_values($other), 0, $count);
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

        return self::firstPerDay($snapshot->timezone, $this->availability->slots($snapshot, $horizon), $minutes, $count);
    }

    /**
     * Volná okna člena na dva týdny dopředu, ze kterých se vybírají první časy s cestou ({@see ReachableTimes::first()});
     * stejná okna jako {@see self::windows()}, `null` = spočítat nejdou.
     */
    public function upcoming(string $workerUserId, AppointmentKind $kind, CarbonImmutable $now): ?OfferableWindows
    {
        $horizon = $this->horizon($workerUserId, $now);

        return $horizon === null ? null : $this->windows($workerUserId, $kind, $horizon, $now);
    }

    /**
     * Volná zaměření člena pro scénář, se stejnou mezí a stejnými zdroji jako při výběru jiného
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
        // Snímek musí vidět i nepřítomnost, která skončí před nejdřívějším začátkem.
        $snapshot = $this->calendar->snapshot($workerUserId, new TimeRange($now, $horizon->end));
        if ($snapshot instanceof CalendarNotConfigured) {
            return [[], null];
        }

        $minutes = $this->kinds->of(AppointmentKind::Survey)->offeredMinutes($snapshot);

        return [
            $minutes === null ? [] : self::firstPerDay($snapshot->timezone, $this->availability->slots($snapshot, $horizon), $minutes, $count),
            $snapshot->returnDate($snapshot->timezone->localDate($now)),
        ];
    }

    /**
     * Jde čas, který parťák zákazníkovi nabízí, pořád podržet: začíná až od nejdřívějšího začátku
     * ({@see HoldDeadline::earliestStart()}) a je volný? Ptá se jen na tenhle čas, ne na to, jestli patří
     * mezi první časy, ty se s hodinami posouvají.
     */
    public function stillFree(string $workerUserId, TimeRange $during, CarbonImmutable $now): bool
    {
        if ($during->start < $this->deadline->earliestStart($now) || ! $this->calendar->connected() || Membership::activeFor($workerUserId) === null) {
            return false;
        }
        $snapshot = $this->calendar->snapshot($workerUserId, $during);

        return ! $snapshot instanceof CalendarNotConfigured
            && array_filter($this->availability->slots($snapshot, $during), fn (TimeRange $window) => $window->contains($during)) !== [];
    }

    /**
     * Volná okna člena za období `$period` (celé místní dny), která smí parťák ukázat zákazníkovi
     * (#435). Stejné zdroje a mez jako u volných časů výše: čekající i domluvené termíny blokují
     * (zákazníkovi se nenabízí čas, který se s jiným čekajícím termínem kryje), okno začíná až od
     * nejdřívějšího začátku a kratší než čas daného druhu vypadne. `null` = spočítat nejdou (viz výše); neznámé
     * není volné, proto to není totéž co prázdná okna.
     *
     * @param  list<string>  $except
     *
     * Okna jsou jen podle kalendáře; o cestu od sousedních termínů dne a z výchozího místa člena je pro
     * zákazníka zkracuje `Appointments\Travel\WindowTravel` (síť, proto až po transakci volajícího).
     *
     * Zakladatel: „nejdriv se bara zepta na adresu, co projde pres
     * geo coding a az potom navrhne schuzky zalozene i na vzdalenosti“. Zakladatel 19. 11. 2026 výběrem (#1197):
     * „Důvod, ne podmínka“. Bára ví, proč adresu potřebuje, a zeptá se sama; termín bez adresy se neblokuje.
     * Bez adresy zákazníka dojezd počítat nejde, výsledek nástroje to řekne a Bára si o ni řekne.
     */
    public function windows(string $workerUserId, AppointmentKind $kind, TimeRange $period, CarbonImmutable $now, array $except = []): ?OfferableWindows
    {
        $earliest = $this->earliest($workerUserId, $now);
        if ($earliest === null) {
            return null;
        }
        // Jen od nejdřívějšího začátku dál: na dny před ní se kalendář ani svátky neptají, minulost pokrývat nemusí.
        $range = $period->end > $earliest ? new TimeRange(max($period->start, $earliest), $period->end) : null;
        // Bez výjimky zůstává výchozí zdroj kalendáře (v kontejneru vázaný na `StoredAppointments`, testy ho přebíjejí).
        $snapshot = $this->calendar->snapshot($workerUserId, $range ?? new TimeRange($earliest, $earliest->addMinute()), $except === [] ? null : new OccupyingAppointments($this->appointments, $except));
        if ($snapshot instanceof CalendarNotConfigured) {
            return null;
        }
        $minutes = $this->kinds->of($kind)->offeredMinutes($snapshot);
        if ($range === null) {
            return new OfferableWindows([], $earliest, $minutes);
        }
        $windows = [];
        foreach ($this->availability->slots($snapshot, $range) as $window) {
            $start = max($window->start, $earliest);
            if ($minutes === null || $start->addMinutes($minutes) <= $window->end) {
                $windows[] = new TimeRange($start, $window->end);
            }
        }

        return new OfferableWindows($windows, $earliest, $minutes);
    }

    /** Od nejdřívějšího začátku na dva týdny dopředu; `null`, když člen ani kalendář nejsou k dispozici. */
    private function horizon(string $workerUserId, CarbonImmutable $now): ?TimeRange
    {
        $from = $this->earliest($workerUserId, $now);

        return $from === null ? null : new TimeRange($from, $from->addDays(self::HORIZON_DAYS));
    }

    /**
     * Odkud parťák čas nabízí ({@see HoldDeadline::earliestStart()}); `null`, když člen ani kalendář nejsou
     * k dispozici, nebo když lhůtu spočítat nejde (firma bez pracovní doby či pracovního dne), takže by ani
     * podržení neprošlo.
     */
    private function earliest(string $workerUserId, CarbonImmutable $now): ?CarbonImmutable
    {
        if (! $this->calendar->connected() || Membership::activeFor($workerUserId) === null) {
            return null;
        }
        try {
            $this->deadline->regular($now);
        } catch (Rejection) {
            return null;
        }

        return $this->deadline->earliestStart($now);
    }

    /**
     * První volné místo v okně, nejvýš jedno za den.
     *
     * @param  list<TimeRange>  $windows  okna od nejdřívějšího začátku, v pořadí
     * @return list<TimeRange>
     */
    public static function firstPerDay(Timezone $timezone, array $windows, int $minutes, int $count): array
    {
        $slots = [];
        $days = [];

        foreach ($windows as $window) {
            $start = $window->start;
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
