<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;

final readonly class RoomAssigned implements TellsConversation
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

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $told[$event->id] = ['action' => 'room_assigned', 'room_id' => $event->aggregateId, 'target_room_id' => $event->payload['target_room_id'], 'person_id' => $event->payload['person_id']];
        }

        return $told;
    }
}
