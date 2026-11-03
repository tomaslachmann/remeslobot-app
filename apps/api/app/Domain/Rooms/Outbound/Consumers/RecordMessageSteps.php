<?php

namespace App\Domain\Rooms\Outbound\Consumers;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\MessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávy parťáka zákazníkovi v deníku (ADR 0033; rozhodnutí zakladatele 3. 11. 2026, bod 6):
 * odeslaná zpráva je „udělal“, stažená před odesláním „zahodil“ s důvodem. Krok vzniká
 * z události změny stavu, která je v transakci se změnou, takže se po pádu workeru neztratí
 * (klíč kroku je odvozený ze zprávy, opakované zpracování ho nezapíše dvakrát). Zprávu
 * smazanou výmazem člověka přeskočí. Schválená odpověď nový krok nedostane, jen změní stav kroku
 * exekutora návrhu ({@see MessageSteps::replied()}).
 */
final readonly class RecordMessageSteps implements Consumer
{
    public function __construct(private MessageSteps $steps) {}

    public function name(): string
    {
        return 'rooms.outbound_steps';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class)) {
            return;
        }
        $status = OutboundStatus::tryFrom(is_string($event->payload['status'] ?? null) ? $event->payload['status'] : '');
        $message = $status === null ? null : RoomMessage::query()->find($event->aggregateId);

        if ($message === null) {
            return;
        }
        if ($message->proposal_id !== null) {
            // Převzetí k odeslání stav kroku nemění, jen výsledek: odesláno, vráceno, neodešlo, nevím.
            if ($status !== OutboundStatus::Dispatching) {
                $this->steps->replied($message, $status);
            }

            return;
        }
        match ($status) {
            OutboundStatus::Sent => $this->steps->sent($message, $event->causationId),
            OutboundStatus::Withdrawn => $this->steps->withdrawn($message, $event->causationId, $message->status_reason ?? 'unknown'),
            default => null,
        };
    }
}
