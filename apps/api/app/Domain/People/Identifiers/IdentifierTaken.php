<?php

namespace App\Domain\People\Identifiers;

use App\Domain\Actions\Rejection;

/**
 * Identifikátor už ve firmě patří jinému člověku. Není to konflikt verze (znovu poslat
 * nepomůže): `Actions::run` vrátí odmítnutí s kódem `identifier_taken` a `owner_person_id`,
 * na které jde navázat sloučením lidí (jen potvrzením, datový model §3).
 */
final class IdentifierTaken extends Rejection
{
    public const string CODE = 'identifier_taken';

    public static function by(Identifier $identifier, string $ownerPersonId): self
    {
        return new self(
            self::CODE,
            "Identifikátor druhu {$identifier->type} už patří jinému člověku.",
            ['type' => $identifier->type, 'owner_person_id' => $ownerPersonId],
        );
    }
}
