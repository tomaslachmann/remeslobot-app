<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Termín potvrdily obě strany. Potvrzený přesun nese původní termín, který nahradil. `agreed_outside_app`: řemeslník
 * zapsal termín domluvený mimo aplikaci (#1598); zákazník o něm ví a potvrzení nedostane.
 */
final class AppointmentAgreed implements ChangeNotice, ChangesLinkedRecord, Cueing, LinksAggregates, TransitionEvent
{
    use BelongsToAppointment;

    public const string OUTSIDE_APP = 'agreed_outside_app';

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
            self::OUTSIDE_APP => Field::boolean(),
        ];
    }

    /**
     * Kdo a na kdy, aby šla oznámení o několika termínech rozlišit (#708). Věta „má potvrzený termín“
     * rod nepotřebuje a z jména ho odhadovat nesmíme (ADR 0041). Bez jména zůstane „zákazník“ jako
     * v ostatních oznámeních; oznámení dostává řemeslník jen o kroku zákazníka.
     *
     * TODO(#296): jméno v textu návrhu i ve vstupu `RaiseProposal` (`action_invocations.input`) smaže až redakce při výmazu člověka (ADR 0040).
     */
    public function noticeText(array $payload, ?NoticedAppointment $appointment): string
    {
        return match (true) {
            $appointment === null => 'Zákazník potvrdil termín.',
            $appointment->customer === null => "Zákazník potvrdil termín: {$appointment->start}.",
            default => "{$appointment->customer} má potvrzený termín {$appointment->start}.",
        };
    }

    public function payloadOf(Appointment $appointment, ?string $superseded): array
    {
        // Domluvu mimo aplikaci nastaví řádek automatu `record_agreed` (`Transition::$eventPayload`).
        return ['job_id' => $appointment->job_id, 'superseded_appointment_id' => $superseded, self::OUTSIDE_APP => false];
    }

    /** Čtení zakázky nese větu stavu podle toho, na koho její termín čeká; domluvený nečeká na nikoho. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
