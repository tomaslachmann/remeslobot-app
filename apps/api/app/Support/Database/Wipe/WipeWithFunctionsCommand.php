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
     * @param  string  $database  jako u rodiče; bez `--database` je null (výchozí spojení)
     */
    #[Override]
    protected function dropAllTables($database): void
    {
        parent::dropAllTables($database);

        $connection = $this->resolveDirectConnectionIfPossible($this->laravel->make(DatabaseManager::class), $database);
        if ($connection instanceof PostgresConnection) {
            ApplicationFunctions::drop($connection);
        }
    }
}
