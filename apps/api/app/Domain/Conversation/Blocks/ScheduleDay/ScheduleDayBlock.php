<?php

namespace App\Domain\Conversation\Blocks\ScheduleDay;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Den v kalendáři řemeslníka („Co mám zítra?“): den a části termínů toho dne v pořadí začátku.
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
        return StrictSchema::objectJson(['date' => ScheduleSlots::DATE, 'appointments' => ScheduleSlots::appointments()]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::orderedBrief($slots, ['date'], 'appointments');
    }
}
