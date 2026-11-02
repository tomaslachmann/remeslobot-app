<?php

namespace App\Support\Database;

use Illuminate\Database\DatabaseTransactionsManager;
use LogicException;

/**
 * Pojistka pro kód, který zapisuje několik agregátů postupně, každý ve vlastní transakci
 * (ADR 0038): ve vnější transakci by se z nich stala jedna. Ptá se správce transakcí
 * Laravelu, takže obalující transakci testů (`RefreshDatabase`) nepočítá.
 */
final class OutsideTransaction
{
    public static function assert(string $caller): void
    {
        $transactions = app('db.transactions');

        if ($transactions instanceof DatabaseTransactionsManager && $transactions->callbackApplicableTransactions()->isNotEmpty()) {
            throw new LogicException("{$caller} zapisuje každý agregát ve vlastní transakci, nesmí běžet uvnitř jiné.");
        }
    }
}
