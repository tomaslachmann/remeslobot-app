<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\PersonKind;

/**
 * Vznikl člověk. Jméno v payloadu není (ADR 0040), role a identifikátory mají vlastní události.
 */
final class PersonCreated implements EventType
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
}
