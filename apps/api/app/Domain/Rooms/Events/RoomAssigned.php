<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

final readonly class RoomAssigned implements EventType
{
    public function name(): string
    {
        return 'room.assigned';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'room';
    }

    public function payload(): array
    {
        return ['target_room_id' => Field::id(), 'person_id' => Field::id()];
    }
}
