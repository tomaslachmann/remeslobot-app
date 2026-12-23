<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\RoomRedirect;

/**
 * Řemeslník řekl „Nezaplatil, připomeň“ a žádná připomínka, kterou už schválil, na odeslání nečekala (#1522; zakladatel
 * 23. 12. 2026: „Připravit další připomínku na kartu“): Bára se nad zákazníkem zamyslí hned a další připomínku mu
 * připraví ke schválení. Agregát je faktura, payload nese místnost zákazníka; částka ani text tu nejsou.
 */
final class InvoiceReminderWanted implements Cueing
{
    public function name(): string
    {
        return 'invoice.reminder_wanted';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'document';
    }

    public function payload(): array
    {
        return ['room_id' => Field::id()];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        $roomId = $event->payload['room_id'] ?? null;
        $room = is_string($roomId) ? RoomRedirect::find($roomId) : null;

        return $room === null ? null : CueSubject::room($room->id);
    }
}
