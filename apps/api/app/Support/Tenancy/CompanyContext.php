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
 */
final class CompanyContext
{
    private static ?string $current = null;

    /**
     * Pozor: vše, co callback vrátí, se musí vyhodnotit uvnitř. Líný výsledek
     * (kurzor, `LazyCollection`, `Builder`) by se četl až po transakci bez
     * kontextu a RLS by tiše nevrátila nic.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(string $companyId, Closure $callback): mixed
    {
        if (! Str::isUuid($companyId)) {
            throw new InvalidArgumentException("Neplatné ID firmy {$companyId}.");
        }
        $companyId = strtolower($companyId);

        return DB::transaction(function () use ($companyId, $callback) {
            $previous = self::$current;

            try {
                self::apply($companyId);
                $result = $callback();
                self::apply($previous);

                return $result;
            } finally {
                // Když SQL selže (i v callbacku, který chybu sám zachytil), je transakce
                // v databázi zablokovaná a rollback vrátí `app.company_id` sám. Stav
                // v PHP se ale musí vrátit vždy, jinak by firma zůstala pro další práci
                // v procesu (worker).
                self::$current = $previous;
            }
        });
    }

    public static function current(): ?string
    {
        return self::$current;
    }

    public static function require(): string
    {
        return self::$current ?? throw new LogicException('Chybí kontext firmy: použij CompanyContext::run().');
    }

    private static function apply(?string $companyId): void
    {
        DB::select("select set_config('app.company_id', ?, true)", [$companyId ?? '']);
        self::$current = $companyId;
    }
}
