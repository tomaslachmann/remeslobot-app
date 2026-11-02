<?php

namespace App\Domain\Calendar\AvailabilityKinds;

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSnapshot;
use App\Support\Time\TimeRange;

interface AvailabilityKind
{
    public function kind(): AppointmentKind;

    /**
     * @param  list<TimeRange>  $free
     * @return list<TimeRange>
     */
    public function candidates(TimeRange $working, array $free, TimeRange $query, CalendarSnapshot $calendar): array;
}
