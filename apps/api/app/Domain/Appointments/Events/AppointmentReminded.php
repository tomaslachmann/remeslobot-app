<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Termín čekající na zákazníka přišel na řadu s jedinou připomínkou zákazníkovi. */
final class AppointmentReminded implements EventType, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.reminded';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()];
    }
}
