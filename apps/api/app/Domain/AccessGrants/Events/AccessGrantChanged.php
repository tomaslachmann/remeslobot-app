<?php

namespace App\Domain\AccessGrants\Events;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/** Stav přístupu se zapsal (#77): který druh a do jakého stavu. Komu patří, v payloadu není. */
final class AccessGrantChanged implements TellsConversation
{
    public function name(): string
    {
        return 'access_grant.changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'access_grant';
    }

    public function payload(): array
    {
        return ['access' => Field::code(), 'state' => Field::oneOf(AccessGrants::OFFERED, AccessGrants::GRANTED, AccessGrants::DECLINED, AccessGrants::REVOKED)];
    }

    public function toldFacts(array $events): array
    {
        $facts = [];
        foreach ($events as $event) {
            /** @var array{access: string, state: string} $payload */
            $payload = $event->payload;
            $facts[$event->id] = ['action' => "access_{$payload['state']}", 'access' => $payload['access']];
        }

        return $facts;
    }
}
