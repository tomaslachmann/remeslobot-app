<?php

namespace App\Domain\People;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hledání člověka podle identifikátoru ve firmě z `CompanyContext::run()`. Páruje jen
 * přesnou shodou normalizované hodnoty: žádná podobnost jmen ani čísel (datový model §3).
 */
final readonly class PersonLookup
{
    public function __construct(private IdentifierTypes $types) {}

    /**
     * @throws InvalidIdentifier neznámý druh nebo neplatná hodnota
     */
    public function byIdentifier(string $type, string $value): ?Person
    {
        return $this->find($this->types->identify($type, $value));
    }

    public function find(Identifier $identifier): ?Person
    {
        return Person::query()
            ->whereHas('identifiers', fn (Builder $query) => $query
                ->where('type', $identifier->type)
                ->where('value_normalized', $identifier->value))
            ->first();
    }
}
