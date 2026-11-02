<?php

namespace App\Domain\Calendar\AvailabilityKinds\Survey;

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AvailabilityKinds\AvailabilityKind;
use App\Domain\Calendar\CalendarSnapshot;
use App\Support\Time\TimeRange;

/** Dělí celou pracovní dobu, nezávisle na začátku dotazu a obsazení. */
final class SurveyAvailability implements AvailabilityKind
{
    public function kind(): AppointmentKind
    {
        return AppointmentKind::Survey;
    }

    public function candidates(TimeRange $working, array $free, TimeRange $query, CalendarSnapshot $calendar): array
    {
        $result = [];
        $start = $working->start;
        while (($end = $start->addMinutes($calendar->surveyMinutes->value)) <= $working->end) {
            $candidate = new TimeRange($start, $end);
            if ($query->contains($candidate)) {
                foreach ($free as $available) {
                    if ($available->contains($candidate)) {
                        $result[] = $candidate;
                        break;
                    }
                }
            }
            $start = $end;
        }

        return $result;
    }
}
