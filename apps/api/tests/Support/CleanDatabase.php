<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Pro testy, které potřebují skutečný commit (bez obalující transakce
 * `RefreshDatabase`): migrace a úklid pod vlastníkem schématu před testem i po něm.
 * Laravel volá `setUpCleanDatabase` a `tearDownCleanDatabase` sám; ručně nevolat.
 */
trait CleanDatabase
{
    /** Referenční data, která se nečistí. */
    private const PRESERVED_TABLES = ['migrations', 'holidays', 'vat_rates', 'rule_templates'];

    protected function setUpCleanDatabase(): void
    {
        TestDatabaseGuard::verify();
        Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
        $this->truncateTables();
    }

    protected function tearDownCleanDatabase(): void
    {
        $this->truncateTables();
    }

    private function truncateTables(): void
    {
        // Pojistka i tady: úklid nesmí nikdy sáhnout na jinou než testovací DB.
        TestDatabaseGuard::verify();
        $owner = DB::connection(Connections::OWNER);
        $tables = array_diff(
            array_column($owner->select("select tablename from pg_tables where schemaname = 'public'"), 'tablename'),
            self::PRESERVED_TABLES,
        );

        if ($tables !== []) {
            $owner->statement('truncate table '.implode(', ', array_map(fn (string $t) => '"'.$t.'"', $tables)).' restart identity cascade');
        }
    }
}
