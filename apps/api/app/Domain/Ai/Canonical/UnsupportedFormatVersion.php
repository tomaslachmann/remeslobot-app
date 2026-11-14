<?php

namespace App\Domain\Ai\Canonical;

use RuntimeException;

/**
 * Záznam je v jiné verzi kanonického formátu, než které kodek umí. Staré záznamy se
 * nemigrují (retence 30 dní); kdo je čte, rozhodne, jestli je přeskočí (admin pohled, eval
 * export), nebo selže (obnova tahu).
 */
final class UnsupportedFormatVersion extends RuntimeException
{
    public static function found(mixed $version): self
    {
        return new self(sprintf(
            'Záznam je ve verzi formátu %s, kodek umí jen %s.',
            is_scalar($version) ? (string) $version : get_debug_type($version),
            implode(', ', Codec::readableVersions()),
        ));
    }
}
