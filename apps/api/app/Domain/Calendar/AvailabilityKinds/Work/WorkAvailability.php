<?php

namespace App\Domain\Calendar\AvailabilityKinds\Work;

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AvailabilityKinds\AvailabilityKind;
use App\Domain\Calendar\CalendarSnapshot;
use App\Support\Time\TimeRange;

/** Práce nemá pevnou délku; vrací souvislé úseky v rozsahu dotazu. */
final class WorkAvailability implements AvailabilityKind
{
    public function kind(): AppointmentKind
    {
        return AppointmentKind::Work;
    }

    public function candidates(TimeRange $working, array $free, TimeRange $query, CalendarSnapshot $calendar): array
    {
        $result = [];
        foreach ($free as $part) {
            if (($withinQuery = $part->intersection($query)) !== null) {
                $result[] = $withinQuery;
            }
        }

        return $result;
    }
}
