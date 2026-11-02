<?php

namespace App\Domain\People\Identifiers;

/**
 * Normalizovaný identifikátor: druh a hodnota v jednom zápisu. Vzniká jen v registru
 * ({@see IdentifierTypes::identify()}), takže hodnota je vždy normalizovaná.
 */
final readonly class Identifier
{
    /**
     * @internal použij {@see IdentifierTypes::identify()}
     */
    public function __construct(
        public string $type,
        public string $value,
    ) {}
}
