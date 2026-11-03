<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Jiné volné časy pro termín, který prohrál srážku (rozhodnutí zakladatele 3 v #27): první
 * volné místo v každém volném okně člena, nejvýš jedno za den, od lhůty termínu (parťák nenabízí
 * čas před lhůtou, rozhodnutí 2) na dva týdny dopředu. Volná okna počítají s čekajícími
 * i domluvenými termíny, takže sporný čas mezi nimi není. Délka je délka zaměření, u práce
 * délka první části. Konkrétní nabízené časy a dojezdy zpřesní #143. Výběr časů (první místo
 * v okně, nejvýš jeden za den, dva týdny) je moje rozhodnutí (implementace).
 */
final readonly class AlternativeSlots
{
    private const int HORIZON_DAYS = 14;

    public function __construct(
        private CompanyCalendar $calendar,
        private Availability $availability,
        private AppointmentKinds $kinds,
    ) {}

    /** @return list<TimeRange> */
    public function for(Appointment $appointment, int $count = 2): array
    {
        $from = $appointment->hold_expires_at ?? CarbonImmutable::now();
        $range = new TimeRange($from, $from->addDays(self::HORIZON_DAYS));
        $snapshot = $this->calendar->snapshot($appointment->worker_user_id, $range);
        if ($snapshot instanceof CalendarNotConfigured) {
            return [];
        }
        $first = $appointment->days()->firstOrFail()->during();
        $minutes = $this->kinds->of($appointment->kind)->offeredMinutes($snapshot) ?? (int) $first->start->diffInMinutes($first->end);
        $slots = [];
        $days = [];

        foreach ($this->availability->slots($snapshot, $range) as $window) {
            $start = max($window->start, $from);
            $end = $start->addMinutes($minutes);
            $day = (string) $snapshot->timezone->localDate($start);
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
