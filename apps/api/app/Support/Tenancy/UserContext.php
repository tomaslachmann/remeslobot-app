<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\TransactionContext;
use Closure;

/**
 * Identita je transakční a platí jen na příslušném spojení. Líné výsledky je nutné
 * vyhodnotit v callbacku; afterCommit běží bez kontextu a musí jej otevřít znovu.
 */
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
     *
     * @param-immediately-invoked-callable $callback
     */
    public static function run(string $userId, Closure $callback, ?string $connection = null): mixed
    {
        return self::context()->run($userId, $callback, $connection);
    }

    public static function current(): ?string
    {
        return self::context()->current();
    }

    public static function active(?string $connection = null): string
    {
        return self::context()->active($connection) ?? throw new \LogicException('Uživatelská data vyžadují UserContext::run() na spojení.');
    }
}
