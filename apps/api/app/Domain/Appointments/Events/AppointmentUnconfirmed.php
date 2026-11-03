<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Zákazník termín do lhůty nepotvrdil. Termín se sám neuvolní a zůstává držený; řemeslník
 * dostane otázku „Uvolnit, nebo ještě počkat?“ (rozhodnutí zakladatele 6 v #27).
 */
final class AppointmentUnconfirmed implements EventType, LinksAggregates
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
}
