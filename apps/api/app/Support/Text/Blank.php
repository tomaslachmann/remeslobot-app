<?php

namespace App\Support\Text;

/**
 * Prázdný text: `null`, nebo jen bílé znaky včetně Unicode mezer (NBSP z registru nebo diktátu), a ořezání
 * okrajů o tytéž znaky. Je to třída znaků, ne zpracování jazyka (ADR 0041).
 */
final class Blank
{
    public static function is(?string $value): bool
    {
        return $value === null || preg_match('/^[\s\p{Z}]*$/u', $value) === 1;
    }

    /**
     * Hodnota bez bílých znaků na okrajích (i Unicode mezer), nebo `null`, když nic nezbude: text na dokladu nemá
     * nést okrajové mezery a zápis téhož textu s nimi není změna.
     */
    public static function trimToNull(?string $value): ?string
    {
        return self::is($value) ? null : (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', (string) $value);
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
