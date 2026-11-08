<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Čekající termín se uvolnil: lhůta (i prodloužená), odmítnutí, uvolnil ho řemeslník, zákazník
 * stáhl svou žádost, zrušili původní termín přesunu, nebo podržení prohrálo srážku. Každý důvod
 * je podnět pro myslící tah (ADR 0044); po `lost_collision` parťák zákazníkovi nabídne jiné časy.
 */
final class AppointmentReleased implements ChangeNotice, Cueing, LinksAggregates, TransitionEvent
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
            'reason' => Field::oneOf(
                EndReason::Expired, EndReason::Unconfirmed, EndReason::Declined, EndReason::Released,
                EndReason::Withdrawn, EndReason::OriginalCancelled, EndReason::LostCollision,
            ),
        ];
    }

    /**
     * Oznámení jen o tom, co řemeslník sám nezpůsobil a jinak by se nedozvěděl: zákazník termín
     * odmítl, stáhl, nebo nepotvrdil ani v prodloužené lhůtě či do začátku termínu. Uvolnění přesunu se zrušeným
     * původním oznámí už zrušení, prohranou srážku rozhodl řemeslník.
     */
    public function noticeText(array $payload, ?NoticedAppointment $appointment): ?string
    {
        return match (EndReason::tryFrom(is_string($payload['reason'] ?? null) ? $payload['reason'] : '')) {
            EndReason::Declined => 'Zákazník nabídnutý termín odmítl.',
            EndReason::Withdrawn => 'Zákazník svou žádost o termín stáhl.',
            EndReason::Unconfirmed => 'Zákazník termín nepotvrdil, uvolnil se.',
            default => null,
        };
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        return ['job_id' => $appointment->job_id, 'reason' => $appointment->end_reason?->value];
    }
}
