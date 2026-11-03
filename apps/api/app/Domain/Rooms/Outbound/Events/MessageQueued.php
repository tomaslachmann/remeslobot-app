<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;

/**
 * Parťák zařadil odchozí zprávu zákazníkovi. V logu je místnost, kanál a původ; text ani
 * adresát ne (ADR 0040).
 */
final readonly class MessageQueued implements EventType
{
    public function __construct(private Channels $channels) {}

    public function name(): string
    {
        return 'room.message_queued';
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
            'initiated_by' => Field::oneOf(...InitiatedBy::cases()),
        ];
    }
}
