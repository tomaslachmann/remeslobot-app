<?php

namespace App\Support\Database\Wipe;

use Illuminate\Database\Console\WipeCommand;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Override;

/**
 * `db:wipe` Laravelu, který v PostgreSQL smaže s tabulkami i funkce aplikace (#377). Stejný
 * příkaz volá `migrate:fresh`, `RefreshDatabase` v testech i příprava paralelní databáze,
 * takže všude platí funkce přesně podle migrací. Nahrazuje vestavěný příkaz v kontejneru
 * (`AppServiceProvider`), volby i chování jinak zůstávají.
 */
final class WipeWithFunctionsCommand extends WipeCommand
{
    /**
     * Tabulky i funkce maže jedna transakce (DDL je v PostgreSQL transakční): když smazání
     * funkcí spadne, zůstane databáze celá i s tabulkou `migrations`. Jinak by další
     * `migrate:fresh` wipe přeskočil, jen migroval a zastaralé funkce převzal.
     *
     * Funkce se mažou před typy, takže `--drop-types` spadne na doméně, jejíž kontrola volá
     * funkci aplikace; aplikace domény nemá.
     *
     * @param  string  $database  jako u rodiče; bez `--database` je null (výchozí spojení)
     */
    #[Override]
    protected function dropAllTables($database): void
    {
        $connection = $this->resolveDirectConnectionIfPossible($this->laravel->make(DatabaseManager::class), $database);
        if (! $connection instanceof PostgresConnection) {
            parent::dropAllTables($database);

            return;
        }

        $connection->transaction(function () use ($database, $connection): void {
            parent::dropAllTables($database);
            ApplicationFunctions::drop($connection);
        });
    }
}
