<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\EndReason;
use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Čekající termín se uvolnil: lhůta, odmítnutí, nebo ho uvolnil řemeslník. */
final class AppointmentReleased implements ChangeNotice, EventType, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.released';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'job_id' => Field::id(),
            'reason' => Field::oneOf(EndReason::Expired, EndReason::Declined, EndReason::Released),
        ];
    }

    public function noticeText(array $payload): string
    {
        return 'Zákazník nabídnutý termín odmítl.';
    }
}
