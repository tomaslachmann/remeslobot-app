<?php

namespace Tests;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Company\Numbers\Configured\ConfiguredAssistantNumbers;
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

abstract class TestCase extends BaseTestCase
{
    /** Číslo parťáka každé firmy v testech, které číslo parťáka nenastaví. */
    public const string TEST_ASSISTANT_NUMBER = '+420296000999';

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

        // Zprávy místnosti jdou SMS z čísla parťáka firmy (#243). Bez čísla i firmy v `vonage.assistant_number`
        // má v testech číslo každá firma ({@see self::TEST_ASSISTANT_NUMBER}); test, který z nich nastaví
        // aspoň jedno, dostane skutečné chování konfigurace (jiná firma čísla nemá).
        $this->app->bind(AssistantNumbers::class, fn () => new class(new ConfiguredAssistantNumbers) implements AssistantNumbers
        {
            public function __construct(private ConfiguredAssistantNumbers $configured) {}

            public function companyFor(string $number): ?string
            {
                return $this->configured->companyFor($number);
            }

            public function numberOf(string $companyId): ?string
            {
                $configured = array_filter([config('vonage.assistant_number.number'), config('vonage.assistant_number.company_id')]);

                return $configured === [] ? TestCase::TEST_ASSISTANT_NUMBER : $this->configured->numberOf($companyId);
            }
        });

        // Joby myšlení (`watcher`) z fronty se v testech jen zapíšou: na `sync` by tah běžel uvnitř akce,
        // která job poslala (vnořená akce s klíčem), na databázové frontě ho vezme až worker ({@see WatcherJobsDeferred}).
        WatcherJobsDeferred::install();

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
