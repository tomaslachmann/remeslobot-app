<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pomocníci pro migrace sdílených tabulek bez firmy (referenční data jako svátky).
 */
final class SharedTable
{
    /**
     * Aplikace smí tabulku jen číst: aplikační roli (ADR 0011) vezme zápis. Volá se
     * v migraci po vytvoření a naplnění tabulky.
     *
     * Roli bere z výchozího spojení aplikace, i z `DB_URL` (getConfig vrací rozparsované).
     * Když role neexistuje nebo migrace běží pod ní, selže nahlas: tichý přeskok by
     * nechal tabulku zapisovatelnou.
     */
    public static function readOnlyForApp(string $table): void
    {
        $appRole = DB::connection('pgsql')->getConfig('username');

        if (! is_string($appRole) || DB::scalar('select exists(select 1 from pg_roles where rolname = ?)', [$appRole]) !== true) {
            throw new RuntimeException("Aplikační role pro revoke na {$table} neexistuje: ".var_export($appRole, true));
        }
        if ($appRole === DB::scalar('select current_user')) {
            throw new RuntimeException("Aplikace a migrace běží pod stejnou rolí {$appRole}; aplikace musí mít vlastní roli (README, Databáze a oddělení firem).");
        }

        $grammar = DB::getQueryGrammar();
        DB::statement("revoke insert, update, delete, truncate on {$grammar->wrapTable($table)} from {$grammar->wrap($appRole)}");
    }
}
