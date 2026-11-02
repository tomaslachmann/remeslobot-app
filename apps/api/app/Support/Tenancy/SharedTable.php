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
        $db = DB::connection($connection);
        Roles::assertMigratable($db, $table, [Roles::APP]);

        $grammar = $db->getQueryGrammar();
        $db->statement("revoke insert, update, delete, truncate on {$grammar->wrapTable($table)} from {$grammar->wrap(Roles::APP)}");
    }
}
