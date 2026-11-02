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
}
