<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Identifiers\IdentifierTypes;

/**
 * Člověk přišel o identifikátor. V logu je jen ID odebraného řádku a druh, hodnota
 * se s řádkem smazala a do logu nepatří (ADR 0040).
 */
final readonly class PersonIdentifierRemoved implements EventType
{
    public function __construct(private IdentifierTypes $types) {}

    public function name(): string
    {
        return 'person.identifier_removed';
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
        return [
            'identifier_id' => Field::id(),
            'type' => Field::oneOf(...$this->types->names()),
        ];
    }
}
