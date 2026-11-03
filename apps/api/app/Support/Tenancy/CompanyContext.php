<?php

namespace App\Support\Tenancy;

use App\Support\Tenancy\Internal\TransactionContext;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Za kterou firmu kód pracuje (ADR 0011, 0038). Dvě úrovně:
 *
 * - `actingFor()` říká jen „za koho pracuju“: v PHP, bez transakce. Stačí tam, kde se čeká
 *   na něco mimo databázi (volání modelu v tahu parťáka trvá desítky sekund): spojení by
 *   jinak celou dobu viselo `idle in transaction`. Záznam volání modelu si firmu bere odtud.
 * - `run()` navíc říká „pracuju s daty firmy“: otevře transakci a nastaví v ní
 *   `app.company_id` pro RLS. Bez něj databáze firemní data nevrátí ani nezapíše, proto
 *   modely s `BelongsToCompany` i `Company` pod samotným `actingFor()` číst odmítnou a stráže zápisu
 *   (`BelongsToCompany`, `Company`) zápis odmítnou ({@see self::active()}). Uvnitř `run()`
 *   platí i `actingFor()`.
 *
 * Firmu nejde přepnout uvnitř žádné z úrovní (ani `actingFor()`, ani `run()` jiné firmy, na
 * žádném spojení): kontext v PHP a `app.company_id` v databázi se nesmí rozejít. Vnořit
 * tutéž firmu jde.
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
    private static ?TransactionContext $context = null;

    private static function context(): TransactionContext
    {
        return self::$context ??= new TransactionContext('app.company_id', 'firmy');
    }

    /**
     * Pracuj za firmu bez transakce. Firemní data tu databáze nevrátí, na ně je `run()`.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @param-immediately-invoked-callable $callback
     */
    public static function actingFor(string $companyId, Closure $callback): mixed
    {
        return self::context()->actingFor($companyId, $callback);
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
     *
     * @param-immediately-invoked-callable $callback
     */
    public static function run(string $companyId, Closure $callback, ?string $connection = null): mixed
    {
        return self::context()->run($companyId, $callback, $connection);
    }

    /**
     * Firma, za kterou kód pracuje (`actingFor()` i `run()`), nezávisle na spojení.
     */
    public static function current(): ?string
    {
        return self::context()->current();
    }

    /**
     * Firma, jejíž data smí kód na daném spojení číst a zapisovat: jen uvnitř `run()` na tom
     * spojení. Samotné `actingFor()` nestačí, RLS by bez `app.company_id` čtení tiše vrátila
     * prázdné a UPDATE a DELETE provedla na 0 řádcích.
     *
     * @param  string|null  $connection  `null` je hlavní spojení
     */
    public static function active(?string $connection = null): string
    {
        $connection ??= DB::getDefaultConnection();

        return self::context()->active($connection) ?? throw new LogicException(sprintf(
            'Firemní data jdou číst a zapisovat jen v CompanyContext::run() na spojení %s; actingFor() říká jen, za koho kód pracuje.',
            $connection,
        ));
    }
}
