<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\TransactionContext;
use Closure;

/** Identita přihlášeného uživatele pouze v transakci na konkrétním spojení. */
final class UserContext
{
    private static ?TransactionContext $context = null;

    private static function context(): TransactionContext
    {
        return self::$context ??= new TransactionContext('app.user_id', 'uživatele');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(string $userId, Closure $callback, ?string $connection = null): mixed
    {
        return self::context()->run($userId, $callback, $connection);
    }

    public static function current(): ?string
    {
        return self::context()->current();
    }
}
