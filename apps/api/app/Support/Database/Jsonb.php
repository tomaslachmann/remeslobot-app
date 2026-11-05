<?php

namespace App\Support\Database;

/** Serializace pro PostgreSQL jsonb, které nemůže uložit znak NUL ani v klíči objektu. */
final class Jsonb
{
    // Sudý počet zpětných lomítek před escape patří k doslovným lomítkům.
    private const string NUL_ESCAPE = <<<'REGEX'
        ~(?<!\\)(?:\\\\)*+\\u0000~
        REGEX;

    /** @throws NulInJsonb */
    public static function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        if (preg_match(self::NUL_ESCAPE, $json) === 1) {
            throw new NulInJsonb;
        }

        return $json;
    }
}
