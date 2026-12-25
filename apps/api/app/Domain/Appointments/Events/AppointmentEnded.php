<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Domluvený termín skončil (10 minut po jeho konci, #229): podnět, aby se parťák zamyslel, co
 * po návštěvě. Stav termínu se nemění.
 */
final class AppointmentEnded implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.ended';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()];
    }

    /** Skončený termín je proběhlá návštěva a tu čtení zakázky nese. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
