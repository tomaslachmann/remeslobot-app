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
        if (! $this->calendar->connected() || Membership::activeFor($workerUserId) === null) {
            return [];
        }
        try {
            $from = $this->deadline->after(CarbonImmutable::now());
        } catch (Rejection) {
            return [];
        }
        $range = new TimeRange($from, $from->addDays(self::HORIZON_DAYS));
        $snapshot = $this->calendar->snapshot($workerUserId, $range);
        if ($snapshot instanceof CalendarNotConfigured) {
            return [];
        }
        $minutes = $this->kinds->of($kind)->offeredMinutes($snapshot) ?? (int) $first->start->diffInMinutes($first->end);

        return $this->firstPerDay($snapshot->timezone, $this->availability->slots($snapshot, $range), $from, $minutes, $count);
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
