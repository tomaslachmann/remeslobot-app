<?php

namespace App\Domain\Assistant\Tools\RecordPerson\Operations;

use App\Support\Registry\NamedRegistry;

/**
 * Registr operací nástroje `record_person` pod tagem {@see self::TAG}. Nástroj operaci jen najde podle jména.
 *
 * @extends NamedRegistry<PersonOperation>
 */
final class PersonOperations extends NamedRegistry
{
    /** Tag modulů registru v kontejneru. */
    public const string TAG = 'assistant.person_operations';

    protected function kind(): string
    {
        return 'Operace nad člověkem';
    }

    protected function type(): string
    {
        return PersonOperation::class;
    }
}
