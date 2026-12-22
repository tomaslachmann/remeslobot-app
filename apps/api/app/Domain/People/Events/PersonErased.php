<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;

/**
 * Osobní údaje člověka události byly vymazány (#296). Nese jen jeho ID, žádné osobní údaje (ADR 0040).
 */
final class PersonErased implements EventType
{
    public function name(): string
    {
        return 'person.erased';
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
