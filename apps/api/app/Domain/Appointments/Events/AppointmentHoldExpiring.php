<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Lhůta na potvrzení termínu, který čeká na zákazníka, se blíží (#229). Jen podnět: zprávu
 * sama neposílá, jestli zákazníkovi termín připomenout, rozhodne myšlení (#231).
 */
final class AppointmentHoldExpiring implements Cueing, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.hold_expiring';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['job_id' => Field::id()];
    }
}
