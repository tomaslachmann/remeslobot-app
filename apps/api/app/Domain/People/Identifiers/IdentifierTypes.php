<?php

namespace App\Domain\People\Identifiers;

use App\Domain\People\PeopleServiceProvider;
use App\Support\Registry\UniqueNames;

/**
 * Registr druhů identifikátorů (pod {@see PeopleServiceProvider::IDENTIFIER_TYPES}).
 * Sestaví se jednou za proces; dva druhy se stejným jménem jsou chyba.
 */
final class IdentifierTypes
{
    /** @var array<string, IdentifierType> */
    private array $types;

    /**
     * @param  iterable<IdentifierType>  $types
     */
    public function __construct(iterable $types)
    {
        $this->types = UniqueNames::index($types, fn (IdentifierType $type) => $type->name(), 'Druh identifikátoru');
    }

    /**
     * Normalizuje hodnotu podle druhu.
     *
     * @throws InvalidIdentifier neznámý druh nebo neplatná hodnota
     */
    public function identify(string $type, string $value): Identifier
    {
        $identifierType = $this->types[$type] ?? throw InvalidIdentifier::unknownType($type);

        return new Identifier($type, $identifierType->normalize($value));
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->types);
    }
}
