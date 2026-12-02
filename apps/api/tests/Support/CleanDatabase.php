<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\DirtyTables;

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
        $this->cleanTables();
    }

    protected function tearDownCleanDatabase(): void
    {
        // Pojistka i tady: úklid nesmí nikdy sáhnout na jinou než testovací DB.
        TestDatabaseGuard::verify();
        $this->cleanTables();
    }

    /** Jen tabulky, na které test sáhl ({@see DirtyTables}); výsledek je stejný jako TRUNCATE všech. */
    private function cleanTables(): void
    {
        DirtyTables::truncate(DB::connection(Connections::OWNER), self::PRESERVED_TABLES);
    }
}
