<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Confirmations\UndeliveredConfirmation;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Potvrzení termínu se ve frontě stáhlo, protože do začátku termínu odejít nemohlo (řemeslník mezitím
 * změnil okno, plánovač doběhl pozdě): řemeslník se to dozví (#673). Co je jasné už při zařazení,
 * řekne dřív {@see CustomerConfirmations}. Termín, který mezitím skončil, se neoznamuje.
 */
final readonly class UndeliveredConfirmations implements Consumer
{
    public function __construct(private UndeliveredConfirmation $undelivered) {}

    public function name(): string
    {
        return 'appointments.undelivered_confirmations';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class)
            || ($event->payload['status'] ?? null) !== OutboundStatus::Withdrawn->value
            || ! in_array($event->payload['reason'] ?? null, UndeliveredConfirmation::REASONS, true)) {
            return;
        }
        $key = RoomMessage::query()->whereKey($event->aggregateId)->value('idempotency_key');
        $appointmentId = is_string($key) ? ConfirmationKey::appointmentId($key) : null;

        if ($appointmentId !== null && Appointment::query()->find($appointmentId)?->standsAgreed() === true) {
            $this->undelivered->tell($event->companyId, $appointmentId);
        }
    }
}
