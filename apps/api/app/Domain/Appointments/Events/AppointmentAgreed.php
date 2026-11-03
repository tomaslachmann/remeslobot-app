<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Termín potvrdily obě strany. Potvrzený přesun nese původní termín, který nahradil. */
final class AppointmentAgreed implements ChangeNotice, EventType, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.agreed';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'job_id' => Field::id(),
            'superseded_appointment_id' => Field::id()->nullable(),
        ];
    }

    public function noticeText(array $payload): string
    {
        return 'Zákazník potvrdil termín.';
    }
}
