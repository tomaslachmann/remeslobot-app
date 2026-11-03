<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentHoldExtended;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\CustomerOutbox;

/**
 * Řemeslník zvolil „ještě počkat“ a lhůta na potvrzení se posunula: připomínce zákazníkovi, která
 * ještě čeká ve frontě, se posune platnost na novou lhůtu (review #186, kolo 4, L-4), ať ji
 * převzetí nestáhne k nabídce, která zase platí. Připomínka už stažená nebo odeslaná zůstane.
 */
final readonly class ReminderValidity implements Consumer
{
    public function __construct(private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return 'appointments.reminder_validity';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        $appointment = $event->is(AppointmentHoldExtended::class) ? Appointment::query()->find($event->aggregateId) : null;

        if ($appointment?->hold_expires_at !== null) {
            $this->outbox->extendValidity(
                Actor::assistant($event->companyId),
                CustomerReminders::key($appointment->id),
                $appointment->hold_expires_at,
                "appointment:{$appointment->id}:reminder_validity:{$event->id}",
            );
        }
    }
}
