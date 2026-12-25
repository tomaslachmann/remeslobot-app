<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Zákazník termín do lhůty nepotvrdil. Podle dohody ho Bára uvolní a dá řemeslníkovi vědět, nebo se ho zeptá
 * „Uvolnit, nebo ještě počkat?“ a termín do té doby zůstává držený ({@see UnconfirmedAppointments}).
 */
final class AppointmentUnconfirmed implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.unconfirmed';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['job_id' => Field::id(), 'version' => Field::integer()];
    }

    /** Větu stavu zakázky nepotvrzení samo nemění, termín čeká dál; Bára si ho ale má před další odpovědí přečíst znovu (#2384). */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
