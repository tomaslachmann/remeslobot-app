<?php

namespace App\Domain\Conversation\Blocks\Visits;

use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Kdy byl řemeslník u zákazníka („Kdy jsem byl u Malého?“): zákazník a jeho domluvené termíny, které už proběhly, od nejnovějšího.
 * `total` je, kolik jich je celkem: blok jich nese jen omezený počet (#602). `person_id` a `initial` jsou pro avatar a detail v šuplíku; starší bloky je nemají.
 */
final readonly class VisitsBlock implements BlockType
{
    public const string NAME = 'visits';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return ScheduleSlots::withOptional(['customer' => '{"type":"string"}', 'visits' => ScheduleSlots::calendarParts()], [
            'customer_short' => '{"type":"string"}', 'person_id' => '{"type":"string"}', 'initial' => '{"type":"string"}', 'total' => '{"type":"integer","minimum":0}',
        ]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::orderedBrief($slots, ['customer'], 'visits');
    }
}
