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

    /** Hodnota bez bílých znaků (i Unicode mezer) na začátku a na konci, nebo `null`, když je prázdná. */
    public static function trim(?string $value): ?string
    {
        if ($value === null || self::is($value)) {
            return null;
        }

        return preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value) ?? $value;
    }
}
