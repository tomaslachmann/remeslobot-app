<?php

namespace App\Domain\Appointments\Kinds\Work;

use App\Domain\Appointments\Kinds\KindRule;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSnapshot;

/** Práce: může trvat víc dní (část na den). Nabízí ji jen řemeslník, délku určuje on. */
final readonly class WorkRule implements KindRule
{
    public function name(): string
    {
        return AppointmentKind::Work->value;
    }

    public function kind(): AppointmentKind
    {
        return AppointmentKind::Work;
    }

    public function assistantMayOffer(): bool
    {
        return false;
    }

    public function validate(array $during): void {}

    public function offeredMinutes(CalendarSnapshot $calendar): ?int
    {
        return null;
    }
}
