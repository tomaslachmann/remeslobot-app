<?php

namespace Tests;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Database\ParallelDatabase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Feature testy obalí transakcí, která se na konci vrátí, hlavní spojení i spojení
     * záznamů volání modelu (`pgsql_log`). Záznam se tu proto nikdy necommitne a druhá
     * transakce na `pgsql_log` je jen savepoint: volání modelu, u kterých záleží na commitu
     * záznamu nebo na jeho vlastní transakci, patří do `tests/Integration`.
     *
     * @var list<string>
     */
    protected array $connectionsToTransact = [Connections::APP, Connections::LOG];

    /** Při `pest --parallel` má každý proces vlastní testovací databázi ({@see ParallelDatabase}). */
    public function createApplication()
    {
        ParallelDatabase::select();
        $app = parent::createApplication();
        ParallelDatabase::prepare();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Testy nikdy nevolají síť; HTTP jen přes Http::fake.
        Http::preventStrayRequests();

        // Spojení skončené aplikace se jinak zavřou až úklidem paměti a sada by vyčerpala
        // `max_connections` (každý test otevírá až čtyři spojení, ADR 0035).
        $this->beforeApplicationDestroyed(function (): void {
            array_map(fn (Connection $connection) => $connection->disconnect(), DB::getConnections());
        });
    }
}
