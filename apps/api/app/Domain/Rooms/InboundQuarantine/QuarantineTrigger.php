<?php

namespace App\Domain\Rooms\InboundQuarantine;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\RoomMessage;

/**
 * Přijatá zpráva, která čeká na karanténu ({@see Extraction::PENDING}), dostane job karantény (#1758). Opakované
 * doručení téže zprávy událost nezapíše, takže druhý job nevznikne. Job jde do fronty v transakci konzumenta (fronta
 * `database` je na stejném spojení): kurzor i job se zapíšou spolu, pád mezi nimi zprávu nezasekne.
 *
 * Začíná od začátku logu, ať job dostane i zpráva přijatá dřív, než konzument poprvé běžel. Rozhoduje stav zprávy,
 * ne událost: zpráva, která už nečeká (přečtená, uložená postaru při příjmu), job nedostane.
 */
final readonly class QuarantineTrigger implements Consumer
{
    public function name(): string
    {
        return 'rooms.inbound_quarantine';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageReceived::class)) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        if ($message !== null && Extraction::awaits($message->quarantine)) {
            dispatch(new ScreenInboundMessage($event->companyId, $message->id));
        }
    }
}
