<?php

namespace App\Domain\People\Identifiers;

/**
 * Normalizovaný identifikátor: druh a hodnota v jednom zápisu. Jinak než normalizací
 * druhem nevznikne, takže hodnota je vždy v zápisu, podle kterého se páruje.
 */
final readonly class Identifier
{
    private function __construct(
        public string $type,
        public string $value,
    ) {}

    /**
     * @throws InvalidIdentifier hodnota není platný identifikátor tohoto druhu
     */
    public static function of(IdentifierType $type, string $raw): self
    {
        return new self($type->name(), $type->normalize($raw));
    }
}
