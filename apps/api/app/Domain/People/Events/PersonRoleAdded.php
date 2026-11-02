<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Roles\PersonRole;

/**
 * Člověk dostal roli (CONTEXT: Role); předchozí role platí dál.
 */
final class PersonRoleAdded implements EventType
{
    public function name(): string
    {
        return 'person.role_added';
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
