<?php

namespace App\Domain\Calendar;

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/** Výpočet volných časů z úplného snímku kalendáře jedné firmy. */
final readonly class Availability
{
    public function __construct(private HolidayCalendar $holidays) {}

    /**
     * Výsledky jsou seřazené intervaly [od, do) v UTC. Zaměření se skládá od začátku
     * každého souvislého volného úseku, bez překryvu; práce vrací celé volné úseky.
     * Výsledek je nabídka, nikoli rezervace. Před vznikem termínu je třeba souběh
     * znovu ověřit atomicky (#27).
     *
     * @return list<TimeRange>
     */
    public function slots(CalendarSnapshot $calendar, SlotKind $kind, TimeRange $range): array
    {
        $first = $calendar->timezone->localDate($range->start);
        $last = $calendar->timezone->localDate($range->end->subMicrosecond());
        $day = CarbonImmutable::parse((string) $first, 'UTC')->startOfDay();
        $end = CarbonImmutable::parse((string) $last, 'UTC')->startOfDay();
        $blocked = $calendar->busyTimes;
        foreach ($calendar->appointments as $appointment) {
            if ($appointment->state->occupiesTime()) {
                $blocked[] = $appointment->during;
            }
        }
        $result = [];
        while ($day <= $end) {
            $date = LocalDate::fromString($day->format('Y-m-d'));
            if (! $this->isAbsent($calendar, $date)) {
                foreach ($calendar->workingHours->on($date, $this->holidays) as [$from, $to]) {
                    $window = (new TimeRange($from, $to))->intersection($range);
                    if ($window === null) {
                        continue;
                    }
                    $free = [$window];
                    foreach ($blocked as $busy) {
                        $free = array_merge(...array_map(fn (TimeRange $part) => $part->without($busy), $free));
                    }
                    foreach ($free as $part) {
                        array_push($result, ...$kind->split($part, $calendar));
                    }
                }
            }
            $day = $day->addDay();
        }

        return $result;
    }

    private function isAbsent(CalendarSnapshot $calendar, LocalDate $date): bool
    {
        foreach ($calendar->absences as $absence) {
            if ($absence->includes($date)) {
                return true;
            }
        }

        return false;
    }
}
