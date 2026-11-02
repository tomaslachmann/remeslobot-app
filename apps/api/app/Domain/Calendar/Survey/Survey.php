<?php

namespace App\Domain\Calendar\Survey;

use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\SlotKind;
use App\Domain\Calendar\TimeRange;

/** Zaměření má pevnou délku nastavenou firmou. */
final class Survey implements SlotKind
{
    public function name(): string
    {
        return 'survey';
    }

    public function split(TimeRange $free, CalendarSnapshot $calendar): array
    {
        $result = [];
        $start = $free->start;
        while (($end = $start->addMinutes($calendar->surveyMinutes)) <= $free->end) {
            $result[] = new TimeRange($start, $end);
            $start = $end;
        }

        return $result;
    }
}
