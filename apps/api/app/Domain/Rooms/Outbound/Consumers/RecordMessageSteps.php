<?php

namespace App\Domain\Rooms\Outbound\Consumers;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\MessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávy parťáka zákazníkovi v deníku (ADR 0033; rozhodnutí zakladatele 3. 11. 2026, bod 6, a 10. 11.
 * 2026 v #291): zpráva bez návrhu je „udělal“ od zařazení, změny stavu mění stav jejího kroku a stažená
 * před odesláním je navíc „zahodil“ s důvodem. Krok vzniká z události zařazení nebo změny stavu, která je
 * v transakci se zprávou, takže se po pádu workeru neztratí (klíč kroku je odvozený ze zprávy, opakované
 * zpracování ho nezapíše dvakrát). Zprávu smazanou výmazem člověka přeskočí. Schválená odpověď nový krok
 * nedostane, jen změní stav kroku exekutora návrhu ({@see MessageSteps::changed()}).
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
        if ($event->is(MessageQueued::class)) {
            $queued = RoomMessage::query()->find($event->aggregateId);
            if ($queued !== null) {
                $this->steps->queued($queued, $event->causationId);
            }

            return;
        }
        $status = $event->is(MessageStatusChanged::class) ? OutboundStatus::tryFrom(is_string($event->payload['status'] ?? null) ? $event->payload['status'] : '') : null;
        $message = $status === null ? null : RoomMessage::query()->find($event->aggregateId);
        $attempt = $event->payload['attempt'] ?? null;
        $reason = $event->payload['reason'] ?? null;

        if ($status !== null && $message !== null) {
            $this->steps->changed($message, $status, is_int($attempt) ? $attempt : $message->attempt, is_string($reason) ? $reason : null, $event->causationId);
        }
    }
}
