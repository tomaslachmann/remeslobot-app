<?php

namespace App\Domain\People\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;
use App\Domain\People\ReplyMode;

/**
 * Řemeslník u člověka zapnul nebo vypnul režim „mluvím jen já“ (#182); payload nese nový režim.
 */
final class PersonReplyModeChanged implements TellsConversation
{
    public function name(): string
    {
        return 'person.reply_mode_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'person';
    }

    public function payload(): array
    {
        return ['reply_mode' => Field::oneOf(...ReplyMode::cases())];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $told[$event->id] = ['action' => 'reply_mode_changed', 'person_id' => $event->aggregateId, 'reply_mode' => $event->payload['reply_mode']];
        }

        return $told;
    }
}
