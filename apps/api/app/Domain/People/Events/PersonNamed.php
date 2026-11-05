<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;

/**
 * Člověk dostal jméno, nebo nové (i při založení). Jméno v payloadu není (ADR 0040).
 */
final class PersonNamed implements EventType
{
    public function name(): string
    {
        return 'person.named';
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
        return [];
    }
}
