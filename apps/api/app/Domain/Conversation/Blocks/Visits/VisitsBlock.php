<?php

namespace App\Domain\Conversation\Blocks\Visits;

use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Kdy byl řemeslník u zákazníka („Kdy jsem byl u Malého?“): zákazník a jeho domluvené termíny, které už proběhly, od nejnovějšího.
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
        return ScheduleSlots::withCustomerShort(['customer' => '{"type":"string"}', 'visits' => ScheduleSlots::appointments()]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::orderedBrief($slots, ['customer'], 'visits');
    }
}
