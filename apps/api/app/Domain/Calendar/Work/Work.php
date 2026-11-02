<?php

namespace App\Domain\Calendar\Work;

use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\SlotKind;
use App\Domain\Calendar\TimeRange;

/** Práce nemá pevnou délku; vrací celé souvislé volné úseky. */
final class Work implements SlotKind
{
    public function name(): string
    {
        return 'work';
    }

    public function split(TimeRange $free, CalendarSnapshot $calendar): array
    {
        return [$free];
    }
}
