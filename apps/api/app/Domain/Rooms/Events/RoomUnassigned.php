<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;

/**
 * Přiřazení místnosti se vrátilo. `reopened_input_ids` jsou vstupy, jejichž zařazená odpověď se
 * zastavila, `unanswered_input_ids` vrácené zprávy, na které nikdo neodpověděl (rozhodnutí zakladatele
 * 8. 11. 2026): parťák na ně odpoví v původní místnosti. `turn_input_ids` jsou vrácené vstupy, které
 * mohl vzít tah nad cílem, a `message_ids` odchozí zprávy navázané na vrácení (#692).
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
        return [
            'target_room_id' => Field::id(),
            'reopened_input_ids' => Field::ids(),
            'turn_input_ids' => Field::ids(),
            'unanswered_input_ids' => Field::ids(),
            'unassigned_at_ms' => Field::integer(),
            'assigned_at_ms' => Field::integer()->nullable(),
            'message_ids' => Field::ids(),
        ];
    }

    public function roomTurn(StoredEvent $event): ?RoomTurnStart
    {
        /** @var array{reopened_input_ids: list<string>, unanswered_input_ids?: list<string>} $payload schéma typu události */
        $payload = $event->payload;
        /** @var list<string> $channels */
        $channels = RoomMessage::query()->whereKey([...$payload['reopened_input_ids'], ...($payload['unanswered_input_ids'] ?? [])])
            ->where('direction', MessageDirection::Inbound)->distinct()->pluck('channel')->all();

        return $channels === [] ? null : new RoomTurnStart($event->aggregateId, $channels, $payload['reopened_input_ids']);
    }
}
