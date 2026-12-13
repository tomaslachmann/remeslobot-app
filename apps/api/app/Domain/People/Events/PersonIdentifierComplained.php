<?php

namespace App\Domain\People\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\RoomCustomer;

/**
 * Příjemce si u poskytovatele stěžoval na zprávu od nás (spam, #1594): na identifikátor už nic neodejde.
 * V logu je jen ID identifikátoru a druh, hodnota ne (ADR 0040).
 *
 * Je to podnět (ADR 0044): parťák se zamyslí nad místností člověka (fakt má ve složce, `spam_complaints`)
 * a řemeslníkovi řekne, co se stalo.
 * Člověk bez místnosti (nebo už sloučený) podnět nedá.
 */
final readonly class PersonIdentifierComplained implements Cueing
{
    public function __construct(private IdentifierTypes $types) {}

    public function name(): string
    {
        return 'person.identifier_complained';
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

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        $roomId = RoomCustomer::roomIdOfPerson($event->aggregateId);

        return $roomId === null ? null : CueSubject::room($roomId);
    }
}
