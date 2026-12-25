<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Domluvený termín skončil: zrušila ho jedna ze stran, nebo ho nahradil potvrzený přesun. */
final class AppointmentCancelled implements ChangeNotice, ChangesLinkedRecord, Cueing, LinksAggregates, TransitionEvent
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
    public function noticeText(array $payload, ?NoticedAppointment $appointment): ?string
    {
        return $payload['reason'] === EndReason::Cancelled->value ? 'Zákazník zrušil domluvený termín.' : null;
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        return ['job_id' => $appointment->job_id, 'reason' => $appointment->end_reason?->value];
    }

    /** Zrušený termín už není domluvený: mění průběh zakázky a její návštěvy, které čtení zakázky nese. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
