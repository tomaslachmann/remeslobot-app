<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;

/**
 * Čekající termín se uvolnil: lhůta (i prodloužená), odmítnutí, uvolnil ho řemeslník, zákazník
 * stáhl svou žádost, zrušili původní termín přesunu, nebo podržení prohrálo srážku. Každý z těch
 * důvodů je podnět pro myslící tah (ADR 0044); po `lost_collision` parťák zákazníkovi nabídne jiné
 * časy. Po vrácení přiřazení nejde o nic, o čem by někomu měla psát: podržení vzniklo omylem (#692).
 */
final class AppointmentReleased implements ChangeNotice, ChangesLinkedRecord, Cueing, LinksAggregates, TransitionEvent
{
    use BelongsToAppointment {
        cueSubject as private appointmentCueSubject;
    }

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
                EndReason::Withdrawn, EndReason::OriginalCancelled, EndReason::LostCollision, EndReason::AssignmentReturned,
            ),
        ];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        return ($event->payload['reason'] ?? null) === EndReason::AssignmentReturned->value ? null : $this->appointmentCueSubject($event);
    }

    /**
     * Oznámení o tom, co řemeslník sám neudělal a jinak by se nedozvěděl: zákazník termín odmítl, stáhl, nebo
     * nepotvrdil ani v prodloužené lhůtě či do začátku termínu, a podržení, které řemeslník do lhůty nepotvrdil,
     * se uvolnilo (#231, review #1344 S1); u nepotvrzené žádosti o přesun věta řekne, že platí původní termín (review
     * #1344 L3; termín, který nejde přečíst, dostane obecnou větu). Uvolnění přesunu se zrušeným původním oznámí už
     * zrušení, prohranou srážku rozhodl řemeslník. TODO(#746): eval vět o vypršelém podržení a přesunu.
     */
    public function noticeText(array $payload, ?NoticedAppointment $appointment): ?string
    {
        return match (EndReason::tryFrom(is_string($payload['reason'] ?? null) ? $payload['reason'] : '')) {
            EndReason::Declined => 'Zákazník nabídnutý termín odmítl.',
            EndReason::Withdrawn => 'Zákazník svou žádost o termín stáhl.',
            EndReason::Unconfirmed => $appointment?->reschedule === true
                ? 'Zákazník nový čas nepotvrdil, tak se uvolnil. Platí původní termín.'
                : 'Zákazník termín nepotvrdil, uvolnil se.',
            EndReason::Expired => $appointment?->reschedule === true
                ? 'Žádost o přesun vypršela, platí původní termín.'
                : 'Podržený termín se uvolnil: lhůta na potvrzení vypršela.',
            default => null,
        };
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        return ['job_id' => $appointment->job_id, 'reason' => $appointment->end_reason?->value];
    }

    /** Čtení zakázky nese větu stavu podle toho, na koho její termín čeká; uvolněný nečeká na nikoho. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
