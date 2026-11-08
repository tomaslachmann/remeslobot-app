<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;

/**
 * Přiřazení místnosti se vrátilo. `reopened_input_ids` jsou vstupy, jejichž zařazená odpověď se
 * zastavila: parťák na ně odpoví znovu v původní místnosti. Bez nich tah nevzniká.
 */
final readonly class RoomUnassigned implements StartsRoomTurn
{
    public function name(): string
    {
        return 'room.unassigned';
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
        return ['target_room_id' => Field::id(), 'reopened_input_ids' => Field::ids()];
    }

    public function roomTurn(StoredEvent $event): ?RoomTurnStart
    {
        /** @var array{reopened_input_ids: list<string>} $payload schéma typu události */
        $payload = $event->payload;
        /** @var list<string> $channels */
        $channels = RoomMessage::query()->whereKey($payload['reopened_input_ids'])
            ->where('direction', MessageDirection::Inbound)->distinct()->pluck('channel')->all();

        return $channels === [] ? null : new RoomTurnStart($event->aggregateId, $channels, $payload['reopened_input_ids']);
    }
}
