<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Pro testy, které potřebují skutečný commit (bez obalující transakce
 * `RefreshDatabase`): migrace a úklid pod vlastníkem schématu.
 */
trait CistaDatabaze
{
    protected function setUpCistaDatabaze(): void
    {
        Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        DB::connection('pgsql_owner')->statement('truncate table memberships, companies, users restart identity cascade');
    }
}
