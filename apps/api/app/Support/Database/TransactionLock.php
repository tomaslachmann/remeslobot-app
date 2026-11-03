<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Zámek podle klíče do konce transakce (`pg_advisory_xact_lock`): transakce se stejným
 * klíčem jdou za sebou až do commitu, takže každá vidí, co zapsala předchozí. Rozsah
 * (`idempotency`, `person_identifier`) odděluje zámky různých účelů; firmu přidává
 * volající do klíče, aby se firmy navzájem nezdržovaly. Sdílený zámek ({@see self::acquireShared()})
 * pustí čtenáře souběžně, ale ne vedle výhradního zámku zápisu se stejným klíčem.
 */
final class TransactionLock
{
    public static function acquire(string $scope, string $key): void
    {
        self::take('pg_advisory_xact_lock', $scope, $key);
    }

    /** Sdílený zámek pro čtení: čeká jen na výhradní zámek se stejným klíčem. */
    public static function acquireShared(string $scope, string $key): void
    {
        self::take('pg_advisory_xact_lock_shared', $scope, $key);
    }

    private static function take(string $function, string $scope, string $key): void
    {
        // Mimo transakci by zámek skončil hned po dotazu a nic by neřadil.
        if (DB::transactionLevel() === 0) {
            throw new LogicException("Zámek {$scope} má smysl jen v transakci.");
        }

        DB::select("select {$function}(hashtextextended(?, 0))", [self::key($scope, $key)]);
    }

    /** Klíč zámku v databázi, třeba pro test, který zámek drží z jiného spojení. */
    public static function key(string $scope, string $key): string
    {
        return "{$scope}:{$key}";
    }
}
