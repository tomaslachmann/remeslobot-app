<?php

namespace App\Support\Tenancy;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Za kterou firmu kód pracuje (ADR 0011, 0038). Dvě úrovně:
 *
 * - `scope()` to řekne jen v PHP a transakci neotevírá. Stačí tam, kde se čeká na něco
 *   mimo databázi (volání modelu v tahu parťáka trvá desítky sekund): spojení by jinak
 *   celou dobu viselo `idle in transaction`. Záznam volání modelu si firmu bere odtud.
 * - `run()` navíc otevře transakci a nastaví v ní `app.company_id` pro RLS. Bez něj
 *   databáze firemní data nevrátí ani nezapíše. Uvnitř `run()` platí i `scope()`.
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
    /** Firma, za kterou kód právě pracuje. */
    private static ?string $current = null;

    /** @var array<string, string|null> firma v `app.company_id` podle spojení, jen uvnitř `run()` */
    private static array $applied = [];

    /**
     * Pracuj za firmu bez transakce. Firemní data tu databáze nevrátí, na ně je `run()`.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function scope(string $companyId, Closure $callback): mixed
    {
        $previous = self::$current;
        self::$current = self::normalize($companyId);

        try {
            return $callback();
        } finally {
            self::$current = $previous;
        }
    }

    /**
     * Pracuj za firmu v transakci s nastaveným `app.company_id`.
     *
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
        $companyId = self::normalize($companyId);
        $connection ??= DB::getDefaultConnection();

        return DB::connection($connection)->transaction(fn () => self::scope($companyId, function () use ($connection, $companyId, $callback) {
            $previous = self::$applied[$connection] ?? null;

            try {
                self::apply($connection, $companyId);
                $result = $callback();
                self::apply($connection, $previous);

                return $result;
            } finally {
                // Když SQL selže (i v callbacku, který chybu sám zachytil), je transakce
                // v databázi zablokovaná a rollback vrátí `app.company_id` sám. Stav
                // v PHP se ale musí vrátit vždy, jinak by neodpovídal databázi.
                self::$applied[$connection] = $previous;
            }
        }));
    }

    /**
     * Firma, za kterou kód pracuje (`scope()` i `run()`), nezávisle na spojení.
     */
    public static function current(): ?string
    {
        return self::$current;
    }

    public static function require(): string
    {
        return self::$current ?? throw new LogicException('Chybí kontext firmy: použij CompanyContext::run(), nebo scope(), když nepotřebuješ transakci.');
    }

    private static function normalize(string $companyId): string
    {
        if (! Str::isUuid($companyId)) {
            throw new InvalidArgumentException("Neplatné ID firmy {$companyId}.");
        }

        return strtolower($companyId);
    }

    private static function apply(string $connection, ?string $companyId): void
    {
        DB::connection($connection)->select("select set_config('app.company_id', ?, true)", [$companyId ?? '']);
        self::$applied[$connection] = $companyId;
    }
}
