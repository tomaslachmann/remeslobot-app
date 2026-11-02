<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\AvailabilityKinds\AvailabilityKinds;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;

/** Výpočet volných časů z úplného snímku kalendáře jednoho člena. */
final readonly class Availability
{
    public function __construct(
        private HolidayCalendar $holidays,
        private AvailabilityKinds $kinds,
        private TravelTimes $travelTimes,
    ) {}

    /**
     * Výsledek je nabídka, nikoli rezervace; #27 musí souběh ověřit atomicky.
     *
     * @return list<TimeRange>
     */
    public function slots(CalendarSnapshot $calendar, AppointmentKind $kind, TimeRange $range, ?string $destination = null): array
    {
        $day = $calendar->timezone->localDate($range->start);
        $last = $calendar->timezone->localDate($range->end->subMicrosecond());
        $blocked = $calendar->busyTimes;
        $activeAppointments = [];
        foreach ($calendar->appointments as $appointment) {
            if ($appointment->state->occupiesTime()) {
                $blocked[] = $appointment->during;
                $activeAppointments[] = $appointment;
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
                    $free = [$working];
                    foreach ($blocked as $busy) {
                        $free = array_merge(...array_map(fn (TimeRange $part) => $part->without($busy), $free));
                    }
                    foreach ($this->kinds->get($kind)->candidates($working, $free, $range, $calendar) as $candidate) {
                        $travel = $this->travelTimes->check($calendar->workerUserId, $candidate, $destination, $activeAppointments);
                        if ($travel === TravelStatus::Unknown) {
                            throw new TravelTimeUnknown;
                        }
                        if ($travel === TravelStatus::Reachable) {
                            $result[] = $candidate;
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
