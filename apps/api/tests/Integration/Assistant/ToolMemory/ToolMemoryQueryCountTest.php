<?php

use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\Schema\Field;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\Risk\GrantedAreas;

/*
 * Kolik práce stojí čerstvost výsledků nástrojů (#2373; výkonnostní rozpočet v `docs/architektura/assistant-core.md`).
 * Počítají se dotazy spojení aplikace, které čtou log událostí nebo snímek transakcí, mezi krokem s rozhodnutím brány
 * a krokem s výsledkem volání. Před #2373 to bylo 10 (u akce 12) a rostlo s každým polem vazby.
 *
 * | Co se měří | Strop |
 * |---|---|
 * | čtení záznamu, výpis, `get_total` | 1 (hranice čtení) |
 * | zápis akcí (`record_payment`) | hranice + agregáty zapsané akcí, nad dotazy, které si čte akce sama |
 * | totéž s přidaným typem události s vazbou | stejný počet |
 * | sestavení bloku paměti, opora částek | po 1 dotazu do logu |
 * | hranice | první dotaz volání spojením aplikace, mimo transakci, READ COMMITTED |
 */

uses(CleanDatabase::class);

// Spouštěč času tahů z `TimeTravel::to()` by jinak zůstal dalšímu souboru testů.
afterEach(fn () => Turns::repairInserts());

/** Typ události s vazbou navíc: počet dotazů na volání nástroje s ním nesmí růst. */
final class QueryCountLinkedEvent implements ChangesLinkedRecord, EventType
{
    public function name(): string
    {
        return 'test.query_count_linked';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'test';
    }

    public function payload(): array
    {
        return ['probe_record_id' => Field::id()];
    }

    public function linkedRecords(): array
    {
        return ['probe_record_id'];
    }
}

/** Scéna s vystavenou fakturou zakázky; vrátí scénu, zakázku a fakturu. */
function queryCountScene(mixed $test): array
{
    TimeTravel::to($test, '2026-11-23 10:00');
    TradesmanTurns::install();
    $scene = Appointments::scene();
    $job = DocumentDrafts::job($scene->company);
    $invoice = DocumentDrafts::create($scene->company, job: $job);
    expect(CompanyActions::run($scene->company, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    BlindFake::knows($job, 'zakázka z přípravy testu');
    BlindFake::knows($invoice, 'faktura z přípravy testu');
    SummedRecordKind::register();
    app()->forgetInstance(TurnTools::class);
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    Turns::drainEvents();

    return [$scene, $job, $invoice];
}

/** Volání nástroje `$tool` nad scénou. */
function queryCountCall(string $tool, string $job, string $invoice): Reply
{
    return Reply::withToolCall($tool, [
        GetRecordTool::NAME => ['address' => InvoicesRecordKind::NAME.'/'.$invoice],
        ListRecordsTool::NAME => ['kind' => InvoicesRecordKind::NAME],
        GetTotalTool::NAME => ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED],
        RecordPaymentTool::NAME => ['document_number' => null, 'amount' => 1000, 'another_instalment' => false, 'job_id' => $job],
    ][$tool], id: 'call_measured');
}

/** Čte dotaz log událostí nebo snímek transakcí? */
function queryCountReadsLog(QueryExecuted $query): bool
{
    return preg_match('/^\s*(select|with)\b/i', $query->sql) === 1 && preg_match('/domain_events|pg_current_snapshot/', $query->sql) === 1;
}

/**
 * Tah s jedním voláním `$call`: dotazy spojení aplikace mezi krokem s rozhodnutím brány a krokem s výsledkem.
 *
 * @return list<QueryExecuted>
 */
function queryCountDuringCall(Appointments $scene, Reply $call): array
{
    $during = [];
    $phase = 'before';
    DB::listen(function (QueryExecuted $query) use (&$during, &$phase): void {
        $step = str_contains($query->sql, 'insert into "assistant_turn_steps"');
        if ($step && in_array(TurnStepKind::GateDecision->value, $query->bindings, true) && $phase === 'before') {
            $phase = 'call';
        } elseif ($step && in_array(TurnStepKind::ToolResult->value, $query->bindings, true)) {
            $phase = 'after';
        } elseif ($phase === 'call' && $query->connectionName === Connections::APP) {
            $during[] = $query;
        }
    });
    TradesmanTurns::ask($scene, 'Podívej se na to.', [$call, Reply::withText('Hotovo.')]);
    expect($phase)->toBe('after');

    return $during;
}

it('volání nástroje čte log nejvýš dvakrát: hranice a agregáty zapsané akcí', function (string $tool, int $limit) {
    [$scene, $job, $invoice] = queryCountScene($this);

    $reads = array_values(array_filter(queryCountDuringCall($scene, queryCountCall($tool, $job, $invoice)), queryCountReadsLog(...)));

    expect(count($reads))->toBeLessThanOrEqual($limit, $tool.': '.count($reads)." dotazů do logu\n".implode("\n", array_map(fn (QueryExecuted $query): string => mb_substr($query->sql, 0, 160), $reads)));
})->with([
    'čtení záznamu' => [GetRecordTool::NAME, 1],
    'výpis' => [ListRecordsTool::NAME, 1],
    'součet' => [GetTotalTool::NAME, 1],
    'zápis akcí' => [RecordPaymentTool::NAME, 2],
]);

it('s přidaným typem události s vazbou se počet dotazů na volání nezmění', function () {
    app()->tag([QueryCountLinkedEvent::class], EventsServiceProvider::TYPES);
    app()->forgetInstance(EventTypes::class);
    [$scene, $job, $invoice] = queryCountScene($this);

    $reads = array_filter(queryCountDuringCall($scene, queryCountCall(GetRecordTool::NAME, $job, $invoice)), queryCountReadsLog(...));

    expect(count($reads))->toBe(1);
});

it('hranice čtení je první dotaz volání spojením aplikace, mimo transakci a v izolaci READ COMMITTED', function () {
    [$scene, $job, $invoice] = queryCountScene($this);
    $level = null;
    DB::listen(function (QueryExecuted $query) use (&$level): void {
        if (str_contains($query->sql, 'pg_snapshot_xmin') && $query->connectionName === Connections::APP) {
            $level ??= $query->connection->transactionLevel();
        }
    });

    $during = queryCountDuringCall($scene, queryCountCall(GetRecordTool::NAME, $job, $invoice));
    $first = array_values(array_filter($during, fn (QueryExecuted $query): bool => ! str_contains($query->sql, 'set_config')))[0] ?? null;

    expect($first?->sql)->toContain('pg_snapshot_xmin')
        ->and($level)->toBe(0)
        ->and(DB::scalar('show transaction_isolation'))->toBe('read committed');
});

it('sestavení bloku paměti i opora částek čtou log jedním dotazem', function () {
    [$scene, $job, $invoice] = queryCountScene($this);
    TradesmanTurns::ask($scene, 'Podívej se na to.', [queryCountCall(GetRecordTool::NAME, $job, $invoice), queryCountCall(ListRecordsTool::NAME, $job, $invoice), Reply::withText('Hotovo.')]);
    TimeTravel::to($this, '2026-11-23 10:04');
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $reads = ['block' => 0, 'support' => 0, 'done' => 0];
    $phase = 'block';
    DB::listen(function (QueryExecuted $query) use (&$reads, &$phase): void {
        $reads[$phase] += queryCountReadsLog($query) ? 1 : 0;
    });

    $support = CompanyContext::run($scene->company->id, function () use ($turn, &$phase): array {
        $block = app(ToolMemory::class)->for($turn, app(TurnModes::class)->of(AssistantMode::Tradesman));
        $phase = 'support';

        return app(ToolMemory::class)->unchangedIn($turn, new Prompt(system: "Rozhovor.\n\n".$block, messages: [Message::user('{}')], purpose: Prompt::PURPOSE_TURN));
    });
    $phase = 'done';

    expect($support)->toHaveCount(2)
        ->and([$reads['block'], $reads['support']])->toBe([1, 1]);
});
