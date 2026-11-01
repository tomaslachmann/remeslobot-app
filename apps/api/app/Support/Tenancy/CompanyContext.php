<?php

namespace App\Support\Tenancy;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Kontext firmy pro jednu transakci (ADR 0011, 0038).
 *
 * `app.company_id` se nastavuje přes `set_config(…, true)`, takže platí jen do konce
 * transakce a na spojení nezůstane. Bez kontextu RLS nevrátí nic a INSERT selže;
 * UPDATE a DELETE by v cizím kontextu jen tiše nic nezměnily, proto je u modelů
 * hlídá `BelongsToCompany` (a `Company`). Hromadný update přes builder, `*Quietly`
 * a `withoutEvents` tuhle kontrolu nemají; RLS je pořád nepustí k cizím datům,
 * jen vrátí 0 řádků.
 *
 * Kontext končí před COMMITem: `DB::afterCommit`, události s `ShouldDispatchAfterCommit`
 * a joby s `afterCommit` běží bez něj a musí si ho otevřít znovu.
 *
 * Kontext patří spojení: každé spojení je vlastní session v databázi. Technický log
 * (`pgsql_log`) si kontext otevře na svém spojení a kontext hlavního spojení tím nezmění.
 */
final class CompanyContext
{
    /** @var array<string, string|null> firma v kontextu podle názvu spojení */
    private static array $current = [];

    /**
     * Pozor: vše, co callback vrátí, se musí vyhodnotit uvnitř. Líný výsledek
     * (kurzor, `LazyCollection`, `Builder`) by se četl až po transakci bez
     * kontextu a RLS by tiše nevrátila nic.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  string|null  $connection  spojení, na kterém transakce s kontextem běží; `null` je hlavní
     * @return T
     */
    public static function run(string $companyId, Closure $callback, ?string $connection = null): mixed
    {
        if (! Str::isUuid($companyId)) {
            throw new InvalidArgumentException("Neplatné ID firmy {$companyId}.");
        }
        $companyId = strtolower($companyId);
        $connection ??= DB::getDefaultConnection();

        return DB::connection($connection)->transaction(function () use ($connection, $companyId, $callback) {
            $previous = self::$current[$connection] ?? null;

            try {
                self::apply($connection, $companyId);
                $result = $callback();
                self::apply($connection, $previous);

                return $result;
            } finally {
                // Když SQL selže (i v callbacku, který chybu sám zachytil), je transakce
                // v databázi zablokovaná a rollback vrátí `app.company_id` sám. Stav
                // v PHP se ale musí vrátit vždy, jinak by firma zůstala pro další práci
                // v procesu (worker).
                self::$current[$connection] = $previous;
            }
        });
    }

    /**
     * Firma v kontextu hlavního spojení.
     */
    public static function current(): ?string
    {
        return self::$current[DB::getDefaultConnection()] ?? null;
    }

    public static function require(): string
    {
        return self::current() ?? throw new LogicException('Chybí kontext firmy: použij CompanyContext::run().');
    }

    private static function apply(string $connection, ?string $companyId): void
    {
        DB::connection($connection)->select("select set_config('app.company_id', ?, true)", [$companyId ?? '']);
        self::$current[$connection] = $companyId;
    }
}
