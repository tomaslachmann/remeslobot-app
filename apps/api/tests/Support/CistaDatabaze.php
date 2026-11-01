<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Pro testy, které potřebují skutečný commit (bez obalující transakce
 * `RefreshDatabase`): migrace a úklid pod vlastníkem schématu před testem i po něm.
 */
trait CistaDatabaze
{
    /** Referenční data, která se nečistí. */
    private const ZACHOVAT = ['migrations', 'holidays'];

    protected function setUpCistaDatabaze(): void
    {
        PojistkaTestovaciDatabaze::over();
        Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        $this->vycisti();
    }

    protected function tearDownCistaDatabaze(): void
    {
        $this->vycisti();
    }

    private function vycisti(): void
    {
        $owner = DB::connection('pgsql_owner');
        $tabulky = array_diff(
            array_column($owner->select("select tablename from pg_tables where schemaname = 'public'"), 'tablename'),
            self::ZACHOVAT,
        );

        if ($tabulky !== []) {
            $owner->statement('truncate table '.implode(', ', array_map(fn (string $t) => '"'.$t.'"', $tabulky)).' restart identity cascade');
        }
    }
}
