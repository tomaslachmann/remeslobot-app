<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Roles\PersonRole;

/**
 * Člověk přišel o roli (CONTEXT: Role); ostatní role platí dál.
 */
final class PersonRoleRemoved implements EventType
{
    public function name(): string
    {
        return 'person.role_removed';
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
        return ['role' => Field::oneOf(...PersonRole::cases())];
    }
}
