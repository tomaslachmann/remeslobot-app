<?php

namespace App\Domain\Conversation\Blocks\ScheduleWeek;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Týden v kalendáři řemeslníka („Co mám tenhle týden?“): první a poslední den týdne (pondělí až neděle) a části termínů v pořadí začátku.
 */
final readonly class ScheduleWeekBlock implements BlockType
{
    public const string NAME = 'schedule_week';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return StrictSchema::objectJson(['from' => ScheduleSlots::DATE, 'to' => ScheduleSlots::DATE, 'appointments' => ScheduleSlots::calendarParts()]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::dayRowsBrief($slots, ['from', 'to'], 'appointments');
    }
}
