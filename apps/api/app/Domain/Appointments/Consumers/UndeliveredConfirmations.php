<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\ConfirmationInRoom;
use App\Domain\Appointments\Confirmations\UndeliveredConfirmation;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Potvrzení termínu se ve frontě stáhlo, protože do začátku termínu odejít nemohlo (řemeslník mezitím
 * změnil okno, plánovač doběhl pozdě), nebo se nedoručilo (zákazník nemá kam psát, poskytovatel ho
 * odmítl): řemeslník se to dozví (#673). Co je jasné už při zařazení, řekne dřív
 * {@see CustomerConfirmations}. Platí to i pro potvrzení, které poslalo myšlení ({@see ConfirmationInRoom::appointmentOf()}):
 * konzument mu ustoupí, takže jinak by nedoručení nikdo neoznámil (review #1969 S2). Termín, který mezitím skončil, se
 * neoznamuje.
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
        if (! $event->is(MessageStatusChanged::class) || ! self::undelivered($event->payload)) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        $appointmentId = $message !== null ? ConfirmationInRoom::appointmentOf($message) : null;

        if ($appointmentId !== null && Appointment::query()->find($appointmentId)?->standsAgreed() === true) {
            $this->undelivered->tell($event->companyId, $appointmentId);
        }
    }

    /**
     * Nedoručená zpráva z jakéhokoli důvodu, stažená jen z důvodu, který znamená „do začátku neodejde“.
     *
     * @param  array<string, mixed>  $change
     */
    private static function undelivered(array $change): bool
    {
        $status = $change['status'] ?? null;

        return $status === OutboundStatus::Failed->value
            || ($status === OutboundStatus::Withdrawn->value && in_array($change['reason'] ?? null, UndeliveredConfirmation::REASONS, true));
    }
}
