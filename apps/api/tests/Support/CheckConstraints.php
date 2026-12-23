<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Čtení CHECKů z `pg_constraint` pro testy, že výčet v kódu a seznam v databázi se shodují.
 */
final class CheckConstraints
{
    /**
     * Řetězcové hodnoty v definici CHECKu (`status in ('a', 'b')` => `['a', 'b']`).
     *
     * @return list<string>
     */
    public static function values(string $constraint): array
    {
        $check = (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$constraint]);
        preg_match_all("/'([^']+)'/", $check, $values);

        return $values[1];
    }

    /**
     * Hodnoty pole JSON v definici CHECKu (`signers <@ '["a", "b"]'::jsonb` => `['a', 'b']`); ostatní řetězce vynechá.
     *
     * @return list<mixed>
     */
    public static function jsonValues(string $constraint): array
    {
        $lists = array_filter(array_map(fn (string $value): mixed => json_decode($value, true), self::values($constraint)), is_array(...));

        return array_merge(...array_map(array_values(...), array_values($lists)));
    }
}
