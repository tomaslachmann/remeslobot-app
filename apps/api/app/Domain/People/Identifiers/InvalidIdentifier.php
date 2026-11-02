<?php

namespace App\Domain\People\Identifiers;

use InvalidArgumentException;

/**
 * Hodnota není platný identifikátor daného druhu, nebo druh neexistuje. Hodnotu zpráva
 * neopakuje: je to osobní údaj a chyba může skončit v logu.
 */
final class InvalidIdentifier extends InvalidArgumentException
{
    public static function of(string $type): self
    {
        return new self("Neplatný identifikátor druhu {$type}.");
    }

    public static function unknownType(string $type): self
    {
        return new self("Neznámý druh identifikátoru {$type}.");
    }
}
