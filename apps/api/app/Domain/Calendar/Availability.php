<?php

namespace App\Domain\Calendar;

use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use LogicException;

/** Celá volná okna jednoho člena; konkrétní termíny a dojezd řeší #143. */
final readonly class Availability
{
    public function __construct(private HolidayCalendar $holidays) {}

    /**
     * Vrací celá volná okna, která mají s dotazem neprázdný průnik; dotaz okna
     * neořezává. Snímek musí pokrýt celé dotčené pracovní úseky, jinak selže.
     * Výsledky nejsou rezervace; #27 musí souběh ověřit atomicky.
     *
     * @return list<TimeRange>
     */
    public function slots(CalendarSnapshot $calendar, TimeRange $range): array
    {
        if (! $calendar->coverage->contains($range)) {
            throw new LogicException('Snímek kalendáře nepokrývá celý rozsah dotazu.');
        }
        $day = $calendar->timezone->localDate($range->start);
        $last = $calendar->timezone->localDate($range->end->subMicrosecond());
        $blocked = $calendar->busyTimes;
        foreach ($calendar->appointments as $appointment) {
            if ($appointment->state->occupiesTime()) {
                $blocked[] = $appointment->during;
            }
        }
        $result = [];
        while ($day->compare($last) <= 0) {
            if (! $this->isAbsent($calendar, $day)) {
                foreach ($calendar->workingHours->on($day, $this->holidays) as [$from, $to]) {
                    $working = new TimeRange($from, $to);
                    if ($working->intersection($range) === null) {
                        continue;
                    }
                    if (! $calendar->coverage->contains($working)) {
                        throw new LogicException('Snímek kalendáře nepokrývá celý pracovní úsek.');
                    }
                    $free = [$working];
                    foreach ($blocked as $busy) {
                        $free = array_merge(...array_map(fn (TimeRange $part) => $part->without($busy), $free));
                    }
                    foreach ($free as $window) {
                        if ($window->intersection($range) !== null) {
                            $result[] = $window;
                        }
                    }
                }
            }
            $day = $day->next();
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
