<?php

namespace App\Domain\Conversation\Blocks\FreeTime;

use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Volno řemeslníka („Kdy mám volno?“): dny, na které se díval, a celá volná okna z kalendáře (`Availability`, #26) v pořadí začátku.
 */
final readonly class FreeTimeBlock implements BlockType
{
    public const string NAME = 'free_time';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return ScheduleSlots::object(['from' => ScheduleSlots::DATE, 'to' => ScheduleSlots::DATE, 'windows' => '{"type":"array","items":'.ScheduleSlots::WINDOW.'}']);
    }
}
