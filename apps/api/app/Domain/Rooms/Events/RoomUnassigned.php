<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;

/**
 * Přiřazení místnosti se vrátilo. `reopened_input_ids` jsou vstupy, jejichž zařazená odpověď se
 * zastavila, `unanswered_input_ids` vrácené zprávy, na které nikdo neodpověděl (rozhodnutí zakladatele
 * 8. 11. 2026): parťák na ně odpoví v původní místnosti. `turn_input_ids` jsou vrácené vstupy, které
 * mohl vzít tah nad cílem, a `message_ids` odchozí zprávy navázané na vrácení (#692). Od verze 2 nese člověka, od
 * kterého se místnost vrátila (`person_id`).
 */
final readonly class RoomUnassigned implements StartsRoomTurn, TellsConversation
{
    use TurnsUnassignedRoom;

    public function name(): string
    {
        return 'room.unassigned';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'room';
    }

    public function payload(): array
    {
        return [
            'target_room_id' => Field::id(),
            'person_id' => Field::id()->nullable(),
            'reopened_input_ids' => Field::ids(),
            'turn_input_ids' => Field::ids(),
            'unanswered_input_ids' => Field::ids(),
            'unassigned_at_ms' => Field::integer(),
            'assigned_at_ms' => Field::integer()->nullable(),
            'message_ids' => Field::ids(),
        ];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $told[$event->id] = ['action' => 'room_unassigned', 'room_id' => $event->aggregateId, 'target_room_id' => $event->payload['target_room_id']]
                + (isset($event->payload['person_id']) ? ['person_id' => $event->payload['person_id']] : []);
        }

        return $told;
    }
}
