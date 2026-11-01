<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Testy mažou data. Nikdy nesmí sáhnout na jinou než testovací databázi,
 * ani přes `DB_OWNER_URL` z lokálního `.env`.
 */
final class PojistkaTestovaciDatabaze
{
    public static function over(): void
    {
        $aplikace = DB::connection()->getDatabaseName();
        $vlastnik = DB::connection('pgsql_owner')->selectOne('select current_database() as db')->db;

        if (! str_ends_with($aplikace, '_test') || $vlastnik !== $aplikace) {
            throw new RuntimeException("Testy běží proti {$aplikace} (vlastník {$vlastnik}), ne proti testovací databázi. Zkontroluj DB_*_URL v .env nebo v prostředí.");
        }
    }
}
