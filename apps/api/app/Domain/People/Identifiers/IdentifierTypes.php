<?php

namespace App\Domain\People\Identifiers;

use App\Domain\People\PeopleServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů identifikátorů (pod {@see PeopleServiceProvider::IDENTIFIER_TYPES}).
 * Sestaví se jednou za proces; dva druhy se stejným jménem jsou chyba.
 *
 * @extends NamedRegistry<IdentifierType>
 */
final class IdentifierTypes extends NamedRegistry
{
    /**
     * Normalizuje hodnotu podle druhu.
     *
     * @throws InvalidIdentifier neznámý druh nebo neplatná hodnota
     */
    public function identify(string $type, string $value): Identifier
    {
        return Identifier::of($this->get($type), $value);
    }

    protected function kind(): string
    {
        return 'Druh identifikátoru';
    }

    protected function type(): string
    {
        return IdentifierType::class;
    }

    protected function missing(string $name): InvalidIdentifier
    {
        return InvalidIdentifier::unknownType($name);
    }
}
