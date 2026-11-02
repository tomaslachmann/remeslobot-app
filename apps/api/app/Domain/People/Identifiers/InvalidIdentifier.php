<?php

namespace App\Domain\People\Identifiers;

use App\Domain\Actions\Rejection;

/**
 * Hodnota není platný identifikátor daného druhu, nebo druh neexistuje. V akci z ní
 * `Actions::run` udělá odmítnutí s kódem `invalid_identifier`. Hodnotu zpráva neopakuje:
 * je to osobní údaj a chyba může skončit v logu.
 */
final class InvalidIdentifier extends Rejection
{
    public const string CODE = 'invalid_identifier';

    public static function of(string $type): self
    {
        return new self(self::CODE, "Neplatný identifikátor druhu {$type}.", ['type' => $type]);
    }

    public static function unknownType(string $type): self
    {
        return new self(self::CODE, "Neznámý druh identifikátoru {$type}.", ['type' => $type]);
    }
}
