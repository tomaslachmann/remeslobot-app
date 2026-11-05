<?php

namespace App\Domain\People;

use App\Domain\Actions\AggregateLookup;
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

    /**
     * Člověk podle hodnoty, u které druh nevíme (řemeslník napsal číslo nebo e-mail). Hodnota,
     * kterou žádný druh neuzná (třeba jméno), nikoho nenajde.
     */
    public function byAnyIdentifier(string $value): ?Person
    {
        foreach ($this->types->all() as $type) {
            try {
                $person = $this->find(Identifier::of($type, $value));
            } catch (InvalidIdentifier) {
                continue;
            }
            if ($person !== null) {
                return $person;
            }
        }

        return null;
    }

    public function find(Identifier $identifier): ?Person
    {
        return Person::query()
            ->whereHas('identifiers', fn (Builder $query) => $query
                ->where('type', $identifier->type)
                ->where('value_normalized', $identifier->value))
            ->first();
    }

    /**
     * Jestli člověk s tímto ID ve firmě existuje. ID, které není UUID, není ničí (žádná
     * chyba SQL z převodu na `uuid`), člověk jiné firmy pod RLS taky ne.
     */
    public function exists(string $personId): bool
    {
        return AggregateLookup::exists(Person::class, $personId);
    }
}
