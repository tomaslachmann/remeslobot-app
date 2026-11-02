<?php

namespace App\Domain\Calendar;

/** Druh určuje, jak z volného úseku vzniknou nabídnutelné časy. */
interface SlotKind
{
    public function name(): string;

    /** @return list<TimeRange> */
    public function split(TimeRange $free, CalendarSnapshot $calendar): array;
}
