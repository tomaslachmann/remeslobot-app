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

    /**
     * Normalizuje kontakt, který o sobě uvedl sám zákazník; druh ho smí odmítnout ({@see AcceptsUnverified}).
     *
     * @throws InvalidIdentifier neznámý druh, neplatná hodnota, nebo ji druh jako neověřenou nepřijme
     */
    public function identifyUnverified(string $type, string $value): Identifier
    {
        $identifierType = $this->get($type);
        $identifier = Identifier::of($identifierType, $value);

        return $identifierType instanceof AcceptsUnverified && ! $identifierType->acceptsUnverified($identifier->value)
            ? throw InvalidIdentifier::of($type)
            : $identifier;
    }

    /**
     * Je celé `$value` platný identifikátor některého druhu (e-mail, telefon)? Text kolem hodnoty
     * neprojde, identifikátor se z věty nevytahuje. Telefon bez předvolby čte region firmy, proto
     * jen v `CompanyContext::run()`.
     */
    public function matchesAny(string $value): bool
    {
        foreach ($this->all() as $type) {
            try {
                Identifier::of($type, $value);

                return true;
            } catch (InvalidIdentifier) {
                continue;
            }
        }

        return false;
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
