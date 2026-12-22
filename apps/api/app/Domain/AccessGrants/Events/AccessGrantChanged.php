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
        return array_column(array_map(fn (StoredEvent $event): array => [$event->id, [
            'what' => 'access_grant_changed', 'access' => $event->payload['access'], 'state' => $event->payload['state'],
        ]], $events), 1, 0);
    }
}
