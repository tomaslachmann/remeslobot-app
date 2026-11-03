<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Rooms\Outbound\OutboundStatus;

/** Odchozí zpráva změnila stav (datový model §9.4); obsah ani adresát v payloadu nejsou. */
final class MessageStatusChanged implements EventType
{
    public function name(): string
    {
        return 'room.message_status_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'room_message';
    }

    public function payload(): array
    {
        return [
            'room_id' => Field::id(),
            'status' => Field::oneOf(...OutboundStatus::cases()),
        ];
    }
}
