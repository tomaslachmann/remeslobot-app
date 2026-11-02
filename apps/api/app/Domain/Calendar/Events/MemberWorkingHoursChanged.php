<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Odkaz na členství a verze; pracovní doba do události nepatří. */
final class MemberWorkingHoursChanged implements EventType
{
    public function name(): string
    {
        return 'calendar.member_working_hours_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'calendar_member_working_hours';
    }

    public function payload(): array
    {
        return ['membership_id' => Field::id(), 'version' => Field::integer()];
    }
}
