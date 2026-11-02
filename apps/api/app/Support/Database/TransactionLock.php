<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Zámek podle klíče do konce transakce (`pg_advisory_xact_lock`): transakce se stejným
 * klíčem jdou za sebou až do commitu, takže každá vidí, co zapsala předchozí. Klíč
 * skládá volající a patří do něj firma, aby se firmy navzájem nezdržovaly.
 */
final class TransactionLock
{
    public static function acquire(string $key): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }
}
