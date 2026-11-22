<?php

namespace App\Domain\Conversation\Blocks\ScheduleDay;

use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Den v kalendáři řemeslníka („Co mám zítra?“): den, části termínů toho dne v pořadí začátku
 * a volná okna mezi nimi (`free`, #602): jen když kalendář zná všechny zdroje a den ještě neskončil, jinak žádná;
 * starší bloky `free` nemají.
 */
final readonly class ScheduleDayBlock implements BlockType
{
    public const string NAME = 'schedule_day';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return ScheduleSlots::withOptional(['date' => ScheduleSlots::DATE, 'appointments' => ScheduleSlots::calendarParts()], ['free' => ScheduleSlots::windows()]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::orderedBrief($slots, ['date'], 'appointments');
    }
}
