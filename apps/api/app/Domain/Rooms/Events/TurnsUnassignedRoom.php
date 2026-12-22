<?php

namespace App\Domain\Rooms\Events;

use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;

/**
 * Tah po vrácení přiřazení: odpovídá v původní místnosti na vrácené vstupy. Čte zprávy, proto stojí mimo typ události,
 * který se přihlásil do rozhovoru ({@see TellsConversation}).
 */
trait TurnsUnassignedRoom
{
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
