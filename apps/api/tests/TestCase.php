<?php

namespace Tests;

use App\Domain\Quarantine\FixedQuarantine;
use App\Domain\Quarantine\Quarantine;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\WatcherJobsDeferred;
use Tests\Support\Database\ParallelDatabase;
use Tests\Support\Risk\GrantedAreas;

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

        // Karanténa mailu, SMS a sdílení je zapnutá i v cizích testech, jen bez modelu (#105): jinak by
        // každá zpráva vzala odpověď fake modelu určenou tahu. Testy karantény si vezmou skutečnou.
        // Vazba, ne instance: `FixedTurnOrigins::allow` zapomíná sdílené instance tříd z `App\`.
        $this->app->bind(Quarantine::class, FixedQuarantine::class);

        // Joby myšlení (`watcher`) z fronty se v testech jen zapíšou: na `sync` by tah běžel uvnitř akce,
        // která job poslala (vnořená akce s klíčem), na databázové frontě ho vezme až worker ({@see WatcherJobsDeferred}).
        WatcherJobsDeferred::install();

        // Povolení oblastí je v testech „zeptá se“ (jedno místo, #1791): testy chování bez povolení na výchozí samostatnosti
        // nezávisí a povolení si zapínají `GrantedAreas::install(true, …)`. Produkční vazbu (`DefaultAreaPermissions`)
        // testuje `DefaultAutonomyTurnTest`.
        GrantedAreas::install(false);

        // Fake model je slepý (#1661): smí poslat jen id, která v promptu viděl. Vyhodnotí se na konci testu.
        BlindFake::begin($this->app, $this);
        $this->beforeApplicationDestroyed(BlindFake::finish(...));

        // Spojení skončené aplikace se jinak zavřou až úklidem paměti a sada by vyčerpala
        // `max_connections` (každý test otevírá až čtyři spojení, ADR 0035).
        $this->beforeApplicationDestroyed(function (): void {
            array_map(fn (Connection $connection) => $connection->disconnect(), DB::getConnections());
        });
    }
}
