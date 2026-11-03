<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Čekající termín se uvolnil: lhůta, odmítnutí, uvolnil ho řemeslník, nebo zákazník stáhl svou žádost. */
final class AppointmentReleased implements ChangeNotice, LinksAggregates, TransitionEvent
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
            'reason' => Field::oneOf(EndReason::Expired, EndReason::Declined, EndReason::Released, EndReason::Withdrawn),
        ];
    }

    public function noticeText(array $payload): string
    {
        return $payload['reason'] === EndReason::Withdrawn->value
            ? 'Zákazník svou žádost o termín stáhl.'
            : 'Zákazník nabídnutý termín odmítl.';
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        return ['job_id' => $appointment->job_id, 'reason' => $appointment->end_reason?->value];
    }
}
