<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\EndReason;
use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Domluvený termín skončil: zrušila ho jedna ze stran, nebo ho nahradil potvrzený přesun. */
final class AppointmentCancelled implements ChangeNotice, EventType, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.cancelled';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'job_id' => Field::id(),
            'reason' => Field::oneOf(EndReason::Cancelled, EndReason::Superseded),
        ];
    }

    /** Nahrazený termín oznámení nemá: řemeslník se dozví o potvrzeném přesunu. */
    public function noticeText(array $payload): ?string
    {
        return $payload['reason'] === EndReason::Cancelled->value ? 'Zákazník zrušil domluvený termín.' : null;
    }
}
