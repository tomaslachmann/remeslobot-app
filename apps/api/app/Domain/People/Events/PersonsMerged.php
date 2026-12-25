<?php

namespace App\Domain\People\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Člověk `from_person_id` se sloučil do člověka události (#1110). Nese jen ID, žádné jméno ani
 * identifikátor (ADR 0040).
 */
final class PersonsMerged implements ChangesLinkedRecord, EventType
{
    public function name(): string
    {
        return 'person.merged';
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
        return ['from_person_id' => Field::id()];
    }

    /** Sloučený člověk je od té chvíle jen přesměrování; událost se zapisuje na výsledného. */
    public function linkedRecords(): array
    {
        return ['from_person_id'];
    }
}
