<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Zámek přes více transakcí a I/O; vždy se uvolní na témže spojení. */
final class SessionLock
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @param-immediately-invoked-callable $callback
     */
    public static function run(string $scope, string $key, Closure $callback): mixed
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Session lock vyžaduje vlastní transakce.');
        }
        $key = TransactionLock::key($scope, $key);
        DB::select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
        try {
            return $callback();
        } finally {
            DB::select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
        }
    }
}
