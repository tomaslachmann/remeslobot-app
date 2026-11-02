<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Rooms\Channels\Channels;

/**
 * Do místnosti přišla zpráva. V logu je jen ID zprávy (agregát), ID místnosti a kanál;
 * obsah, odesílatel ani jeho číslo ne (ADR 0040). Kdo psal, se čte z `room_messages`.
 */
final readonly class MessageReceived implements EventType
{
    public function __construct(private Channels $channels) {}

    public function name(): string
    {
        return 'room.message_received';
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
            'channel' => Field::oneOf(...$this->channels->names()),
        ];
    }
}
