<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Migrace běží pod vlastníkem schématu, testy pod aplikační rolí bez BYPASSRLS.
 */
trait RefreshDatabaseAsOwner
{
    use RefreshDatabase {
        migrateFreshUsing as private laravelMigrateFreshUsing;
    }

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        PojistkaTestovaciDatabaze::over();

        return [...$this->laravelMigrateFreshUsing(), '--database' => 'pgsql_owner'];
    }
}
