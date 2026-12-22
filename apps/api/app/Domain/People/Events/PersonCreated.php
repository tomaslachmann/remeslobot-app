<?php

namespace App\Domain\People\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;
use App\Domain\People\PersonKind;

/**
 * Vznikl člověk. Jméno v payloadu není (ADR 0040), role a identifikátory mají vlastní události.
 */
final class PersonCreated implements TellsConversation
{
    public function name(): string
    {
        return 'person.created';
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
        return ['kind' => Field::oneOf(...PersonKind::cases())];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $told[$event->id] = ['action' => 'person_created', 'person_id' => $event->aggregateId, 'kind' => $event->payload['kind']];
        }

        return $told;
    }
}
