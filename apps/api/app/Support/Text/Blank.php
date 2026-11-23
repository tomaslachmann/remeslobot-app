<?php

namespace App\Support\Text;

/**
 * Prázdný text: `null`, nebo jen bílé znaky včetně Unicode mezer (NBSP z registru nebo diktátu). Je to třída
 * znaků, ne zpracování jazyka (ADR 0041).
 */
final class Blank
{
    public static function is(?string $value): bool
    {
        return $value === null || preg_match('/^[\s\p{Z}]*$/u', $value) === 1;
    }

    /** Hodnota, nebo `null`, když je prázdná; neprázdnou vrátí beze změny. */
    public static function toNull(?string $value): ?string
    {
        return self::is($value) ? null : $value;
    }
}
