<?php

namespace App\Support\Database;

use LogicException;

/**
 * Pojistka pro kód, který zapisuje několik agregátů postupně, každý ve vlastní transakci
 * (ADR 0038): ve vnější transakci by se z nich stala jedna. Stejně hlídá kód, který do transakce
 * nepatří z jiného důvodu (čeká na síť); ten důvod předá. Ptá se správce transakcí Laravelu,
 * takže obalující transakci testů (`RefreshDatabase`) nepočítá.
 */
final class OutsideTransaction
{
    /**
     * @param  string|null  $reason  proč volající do transakce nepatří, když agregáty postupně
     *                               nezapisuje (třeba volá síť); věta pokračuje za jménem volajícího
     */
    public static function assert(string $caller, ?string $reason = null): void
    {
        if (app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            $reason ??= 'zapisuje každý agregát ve vlastní transakci, nesmí běžet uvnitř jiné';

            throw new LogicException("{$caller} {$reason}.");
        }
    }
}
