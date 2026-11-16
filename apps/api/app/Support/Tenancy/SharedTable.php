<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Pomocníci pro migrace sdílených tabulek bez firmy (referenční data jako svátky).
 */
final class SharedTable
{
    /**
     * Aplikace smí tabulku jen číst: aplikační roli ({@see Roles::APP}, ADR 0011) vezme
     * zápis. Volá se v migraci po vytvoření a naplnění tabulky, `$connection` je spojení,
     * pod kterým migrace běží (výchozí, stejně jako u `CompanyTable::enableRls`). Když role
     * neexistuje nebo migrace běží pod ní, selže nahlas ({@see Roles::assertMigratable()}).
     */
    public static function readOnlyForApp(string $table, ?string $connection = null): void
    {
        self::revokeFromApp($table, 'insert, update, delete, truncate', $connection);
    }

    /**
     * Aplikace smí do tabulky jen připisovat a číst (referenční data stahovaná za provozu, třeba
     * denní kurz): změnu a mazání aplikační roli vezme. Jinak jako {@see self::readOnlyForApp()}.
     */
    public static function appendOnlyForApp(string $table, ?string $connection = null): void
    {
        self::revokeFromApp($table, 'update, delete, truncate', $connection);
    }

    private static function revokeFromApp(string $table, string $privileges, ?string $connection): void
    {
        $db = DB::connection($connection);
        Roles::assertMigratable($db, $table, [Roles::APP]);

        $grammar = $db->getQueryGrammar();
        $db->statement("revoke {$privileges} on {$grammar->wrapTable($table)} from {$grammar->wrap(Roles::APP)}");
    }
}
