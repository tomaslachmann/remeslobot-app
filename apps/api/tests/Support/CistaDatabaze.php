<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Pro testy, které potřebují skutečný commit (bez obalující transakce
 * `RefreshDatabase`): migrace a úklid pod vlastníkem schématu před testem i po něm.
 * Laravel volá `setUpCistaDatabaze` a `tearDownCistaDatabaze` sám; ručně nevolat.
 */
trait CistaDatabaze
{
    /** Referenční data, která se nečistí. */
    private const ZACHOVAT = ['migrations', 'holidays', 'vat_rates'];

    protected function setUpCistaDatabaze(): void
    {
        PojistkaTestovaciDatabaze::over();
        Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
        $this->vycisti();
    }

    protected function tearDownCistaDatabaze(): void
    {
        $this->vycisti();
    }

    private function vycisti(): void
    {
        // Pojistka i tady: úklid nesmí nikdy sáhnout na jinou než testovací DB.
        PojistkaTestovaciDatabaze::over();
        $owner = DB::connection(Connections::OWNER);
        $tabulky = array_diff(
            array_column($owner->select("select tablename from pg_tables where schemaname = 'public'"), 'tablename'),
            self::ZACHOVAT,
        );

        if ($tabulky !== []) {
            $owner->statement('truncate table '.implode(', ', array_map(fn (string $t) => '"'.$t.'"', $tabulky)).' restart identity cascade');
        }
    }
}
