<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Transakce, jejíž closure PHPStan bere jako volanou hned: odmítnutí (`Rejection`) z ní je
 * odmítnutí volající metody a ta ho musí mít v `@throws`, jinak by ho Scramble nedal do
 * kontraktu (#207). `DB::transaction` to v PHPDocu nemá a vlastní stub koliduje se stuby
 * Larastanu, proto closure, která odmítá, jde přes tuhle třídu.
 */
final class Transaction
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  string|null  $connection  `null` je hlavní spojení
     * @return T
     *
     * @param-immediately-invoked-callable $callback
     */
    public static function run(Closure $callback, ?string $connection = null): mixed
    {
        return DB::connection($connection)->transaction(fn () => $callback());
    }
}
