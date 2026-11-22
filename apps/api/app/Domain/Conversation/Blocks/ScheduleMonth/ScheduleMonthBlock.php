<?php

namespace App\Domain\Conversation\Blocks\ScheduleMonth;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Měsíc v kalendáři řemeslníka („Jak vypadá listopad?“): měsíc `YYYY-MM` a části termínů v pořadí začátku.
 */
final readonly class ScheduleMonthBlock implements BlockType
{
    public const string NAME = 'schedule_month';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return StrictSchema::objectJson(['month' => '{"type":"string","pattern":"^\\\\d{4}-\\\\d{2}$"}', 'appointments' => ScheduleSlots::calendarParts()]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::brief($slots, ['month'], 'appointments');
    }
}
