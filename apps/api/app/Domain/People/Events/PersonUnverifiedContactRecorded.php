<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Identifiers\IdentifierTypes;

/**
 * Zákazník o sobě uvedl telefon nebo e-mail, který nikdo neověřil (#804). V logu je jen druh, hodnota
 * zůstává u člověka (ADR 0040).
 */
final readonly class PersonUnverifiedContactRecorded implements EventType
{
    public function __construct(private IdentifierTypes $types) {}

    public function name(): string
    {
        return 'person.unverified_contact_recorded';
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
        return ['type' => Field::oneOf(...$this->types->names())];
    }
}
