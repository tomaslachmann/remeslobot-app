<?php

namespace App\Support\Database;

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
        if (app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            throw new LogicException("{$caller} zapisuje každý agregát ve vlastní transakci, nesmí běžet uvnitř jiné.");
        }
    }
}
