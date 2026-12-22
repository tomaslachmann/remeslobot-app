<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;

/**
 * Parťák zařadil odchozí zprávu zákazníkovi. V logu je místnost, kanál a původ; text ani
 * adresát ne (ADR 0040). Od verze 2 nese i člověka místnosti (`person_id`, místnost bez člověka `null`) a autora
 * (`author`): do rozhovoru se hlásí jen zpráva, kterou řemeslník napsal sám („Píšu sám“).
 */
final readonly class MessageQueued implements TellsConversation
{
    public function name(): string
    {
        return 'room.message_queued';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'room_message';
    }

    public function payload(): array
    {
        return [
            'room_id' => Field::id(),
            'person_id' => Field::id()->nullable(),
            'channel' => Field::code(),
            'initiated_by' => Field::oneOf(...InitiatedBy::cases()),
            'author' => Field::oneOf(...AuthorKind::cases()),
        ];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            // Verze 1 autora nenese: nejde poznat, že ji napsal sám.
            if (($event->payload['author'] ?? null) === AuthorKind::Tradesman->value) {
                $told[$event->id] = ['action' => 'message_written', 'message_id' => $event->aggregateId, 'room_id' => $event->payload['room_id'], 'person_id' => $event->payload['person_id'], 'channel' => $event->payload['channel']];
            }
        }

        return $told;
    }
}
