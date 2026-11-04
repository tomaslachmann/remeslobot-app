<?php

namespace App\Domain\Crystallization\Values\Person;

use App\Domain\Crystallization\Values\StructuredValue;

/** Osoba z kontextu firmy (`kdo`): její `person_id` a jak ji řemeslník řekl. */
final readonly class PersonValue extends StructuredValue
{
    public const string NAME = 'person';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'person_id' => ['type' => 'string', 'description' => 'id osoby z kontextu firmy; prázdné, když osobu kontext nezná'],
            'said' => ['type' => 'string', 'description' => 'jak řemeslník osobu řekl'],
        ];
    }
}
