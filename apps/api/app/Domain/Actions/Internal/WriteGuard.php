<?php

namespace App\Domain\Actions\Internal;

use Illuminate\Support\Facades\DB;

/**
 * Příznak `app.in_action` pro transakci: ID firmy, za kterou právě běží akce.
 * RLS povolí zápis jen do řádků této firmy, takže zápis mimo `Actions::run`
 * i zápis do cizí firmy uvnitř akce databáze odmítne (ADR 0035, 0038).
 * Vnořená akce příznak dočasně přepne a po skončení vrátí; akci za jinou firmu uvnitř
 * akce nepustí už `CompanyContext::run()`.
 */
final class WriteGuard
{
    /** @var list<string> */
    private static array $stack = [];

    public static function open(string $companyId): void
    {
        // Do zásobníku až po úspěšném SQL: když `set_config` selže (spadlé spojení),
        // nesmí proces zůstat se stavem, který neodpovídá databázi.
        self::apply($companyId);
        self::$stack[] = $companyId;
    }

    public static function close(): void
    {
        array_pop(self::$stack);
        self::apply(self::$stack === [] ? '' : self::$stack[array_key_last(self::$stack)]);
    }

    /**
     * Po chybě je transakce zablokovaná a rollback vrátí příznak sám;
     * srovnat se musí jen zásobník v PHP.
     */
    public static function abandon(): void
    {
        array_pop(self::$stack);
    }

    private static function apply(string $companyId): void
    {
        DB::select("select set_config('app.in_action', ?, true)", [$companyId]);
    }
}
