<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Identifiers\IdentifierTypes;

/**
 * Člověk dostal identifikátor. V logu je jen jeho ID a druh, hodnota (číslo, adresa)
 * zůstává v `person_identifiers` (ADR 0040).
 */
final readonly class PersonIdentifierAdded implements EventType
{
    public function __construct(private IdentifierTypes $types) {}

    public function name(): string
    {
        return 'person.identifier_added';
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
