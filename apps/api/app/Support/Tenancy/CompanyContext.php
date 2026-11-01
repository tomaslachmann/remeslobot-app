<?php

namespace App\Support\Tenancy;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Kontext firmy pro jednu transakci (ADR 0011, 0038).
 *
 * `app.company_id` se nastavuje přes `set_config(…, true)`, takže platí jen do konce
 * transakce a na spojení nezůstane. Bez kontextu RLS nevrátí nic a zápis selže.
 */
final class CompanyContext
{
    private static ?string $current = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(string $companyId, Closure $callback): mixed
    {
        return DB::transaction(function () use ($companyId, $callback) {
            $previous = self::$current;
            self::apply($companyId);

            try {
                $result = $callback();
            } catch (Throwable $e) {
                // Transakce je po chybě v databázi zablokovaná a rollback vrátí
                // `app.company_id` sám. Vrátit se musí jen stav v PHP, jinak by
                // kontext této firmy zůstal pro další práci v procesu (worker).
                self::$current = $previous;

                throw $e;
            }

            self::apply($previous);

            return $result;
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
