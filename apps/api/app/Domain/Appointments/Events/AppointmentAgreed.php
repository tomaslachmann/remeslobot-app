<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Termín potvrdily obě strany. Potvrzený přesun nese původní termín, který nahradil. */
final class AppointmentAgreed implements ChangeNotice, Cueing, LinksAggregates, TransitionEvent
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

    /**
     * Kdo a na kdy, aby šla oznámení o několika termínech rozlišit (#708). Jméno stojí mimo sloveso:
     * rod z něj odhadovat nesmíme (ADR 0041), „potvrzen“ se shoduje s termínem. Bez jména zůstane
     * „zákazník“ jako v ostatních oznámeních; oznámení dostává řemeslník jen o kroku zákazníka.
     *
     * TODO(#296): návrh si text nechá i se jménem; výmaz člověka ho musí vyprázdnit (ADR 0040).
     */
    public function noticeText(array $payload, ?NoticedAppointment $appointment): string
    {
        return match (true) {
            $appointment === null => 'Zákazník potvrdil termín.',
            $appointment->customer === null => "Zákazník potvrdil termín: {$appointment->start}.",
            default => "Termín potvrzen: {$appointment->customer}, {$appointment->start}.",
        };
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        return ['job_id' => $appointment->job_id, 'superseded_appointment_id' => $superseded];
    }
}
