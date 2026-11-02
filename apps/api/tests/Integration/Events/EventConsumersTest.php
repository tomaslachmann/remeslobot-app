<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\Internal\ConsumerFailed;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\Akce\Pocitadlo;
use Tests\Support\CistaDatabaze;
use Tests\Support\Events\RecordingConsumer;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\TestEvents;
use Tests\Support\Firmy;

// Konzumenti čtou jen commitnuté události pod hranicí nejstarší rozpracované transakce,
// proto tyhle testy běží bez obalující transakce (ADR 0038).
uses(CistaDatabaze::class);

beforeEach(fn () => TestEvents::register());

function recordValue(Company $company, int $value): void
{
    app(Actions::class)->run(Actor::system($company->id), new RecordTestEvent($value));
}

/**
 * Událost zapsaná vlastníkem v jeho vlastní transakci, kterou test drží otevřenou.
 *
 * @return int pořadí `seq` zapsané události
 */
function recordAsOwner(Connection $owner, Company $company, int $value): int
{
    return (int) $owner->table('domain_events')->insertGetId([
        'id' => (string) Str::uuid7(),
        'company_id' => $company->id,
        'type' => 'test.happened',
        'schema_version' => 1,
        'aggregate_type' => 'test',
        'aggregate_id' => (string) Str::uuid7(),
        'actor_kind' => 'system',
        'causation_id' => $owner->table('action_invocations')->where('company_id', $company->id)->value('id'),
        'payload' => json_encode(['value' => $value]),
    ], 'seq');
}

function consume(): int
{
    return app(EventConsumers::class)->run();
}

/**
 * @return list<mixed> hodnoty testovacích událostí v pořadí, v jakém je konzument zpracoval
 */
function processedValues(): array
{
    return array_column(array_filter(RecordingConsumer::$processed, fn (array $event) => $event['type'] === 'test.happened'), 'value');
}

function seqOfValue(Company $company, int $value): int
{
    return CompanyContext::run($company->id, fn () => (int) DB::table('domain_events')->where('payload->value', (string) $value)->value('seq'));
}

it('konzument zpracuje události všech firem v pořadí, každou jen s RLS její firmy', function () {
    [$a, $b] = Firmy::dve();
    recordValue($a, 1);
    recordValue($b, 2);
    recordValue($a, 3);
    $seen = [];
    RecordingConsumer::$effect = function ($event) use (&$seen) {
        $seen[] = [$event->companyId, DB::table('domain_events')->distinct()->pluck('company_id')->all()];
    };

    expect(consume())->toBe(5)
        ->and(processedValues())->toBe([1, 2, 3])
        ->and(array_column(RecordingConsumer::$processed, 'company'))->toBe([$a->id, $b->id, $a->id, $b->id, $a->id])
        ->and(array_map(fn (array $visible) => $visible[1] === [$visible[0]], $seen))->each->toBeTrue()
        ->and(CompanyContext::current())->toBeNull()
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null])
        ->and(consume())->toBe(0);
});

it('když mladší transakce s vyšším seq commitne dřív, konzument na starší počká a nepřeskočí ji', function () {
    [$a] = Firmy::dve();
    consume();
    $owner = DB::connection(Connections::OWNER);

    $owner->beginTransaction();
    $first = recordAsOwner($owner, $a, 1);
    recordValue($a, 2);

    expect(seqOfValue($a, 2))->toBeGreaterThan($first)
        ->and(consume())->toBe(0);

    $owner->commit();

    expect(consume())->toBe(2)
        ->and(processedValues())->toBe([1, 2]);
});

it('když starší transakce s vyšším seq commitne dřív než mladší s nižším, konzument nižší seq nepřeskočí', function () {
    [$a] = Firmy::dve();
    consume();
    $owner = DB::connection(Connections::OWNER);
    // Akce má transakci od zápisu příkazu; uprostřed ní začne mladší transakce a zapíše dřív.
    RecordTestEvent::$during = function () use ($owner, $a) {
        $owner->beginTransaction();
        recordAsOwner($owner, $a, 1);
    };

    recordValue($a, 2);
    RecordTestEvent::$during = null;

    expect(seqOfValue($a, 2))->toBeGreaterThan((int) $owner->table('domain_events')->where('payload->value', '1')->value('seq'))
        ->and(consume())->toBe(1)
        ->and(processedValues())->toBe([2]);

    $owner->commit();

    expect(consume())->toBe(1)
        ->and(processedValues())->toBe([2, 1]);
});

it('po restartu konzument pokračuje od kurzoru a nic nezpracuje dvakrát', function () {
    [$a] = Firmy::dve();
    foreach ([1, 2, 3] as $value) {
        recordValue($a, $value);
    }
    Exceptions::fake();
    RecordingConsumer::$failOn = 2;

    consume();

    expect(processedValues())->toBe([1]);
    Exceptions::assertReported(fn (ConsumerFailed $e) => str_contains($e->getMessage(), 'Konzument test.recording nezpracoval událost '.seqOfValue($a, 2)));

    // Nová instance je nový proces workeru: má jen kurzor v databázi.
    RecordingConsumer::$failOn = null;
    consume();
    consume();

    expect(processedValues())->toBe([1, 2, 3]);
});

it('zápis konzumenta se commitne s posunem kurzoru, nebo s ním zmizí', function () {
    [$a] = Firmy::dve();
    foreach ([1, 2, 3] as $value) {
        recordValue($a, $value);
    }
    Exceptions::fake();
    RecordingConsumer::$failOn = 2;
    RecordingConsumer::$effect = function ($event) {
        if ($event->type === 'test.happened') {
            app(Actions::class)->run(Actor::system($event->companyId), new Pocitadlo);
        }
    };
    $consumerWrites = fn () => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', Pocitadlo::class)->count());

    consume();
    expect($consumerWrites())->toBe(1);

    RecordingConsumer::$failOn = null;
    consume();
    expect($consumerWrites())->toBe(3);
});

it('událost, kterou mezitím zpracoval jiný worker, se znovu nezpracuje', function () {
    [$a] = Firmy::dve();
    consume();
    recordValue($a, 1);
    recordValue($a, 2);
    $otherWorker = true;
    // Těsně před posunem kurzoru ho jiný worker posune za první událost.
    DB::beforeExecuting(function (string $sql) use (&$otherWorker) {
        if ($otherWorker && str_starts_with($sql, 'update event_consumers')) {
            $otherWorker = false;
            DB::connection(Connections::OWNER)->update(<<<'SQL'
                update event_consumers c set last_tx_id = e.tx_id, last_seq = e.seq
                from domain_events e where c.name = 'test.recording' and e.payload->>'value' = '1'
                SQL);
        }
    });

    expect(consume())->toBe(0)
        ->and(consume())->toBe(1)
        ->and(processedValues())->toBe([2]);
});

it('worker events:work --once zpracuje všechno po dávkách a skončí', function () {
    [$a] = Firmy::dve();
    foreach (range(1, 5) as $value) {
        recordValue($a, $value);
    }

    $this->artisan('events:work', ['--once' => true, '--batch' => 2])->assertSuccessful();

    expect(processedValues())->toBe([1, 2, 3, 4, 5]);
});

it('místa událostí napříč firmami vrátí aplikaci jen úzká funkce: pořadí a firma, bez obsahu', function () {
    [$a, $b] = Firmy::dve();
    $function = 'domain_event_positions(xid8, bigint, integer)';

    $positions = DB::select("select * from domain_event_positions('0', 0, 100)");

    expect(array_keys((array) $positions[0]))->toBe(['tx_id', 'seq', 'company_id'])
        ->and(array_column($positions, 'company_id'))->toBe([$a->id, $b->id])
        ->and(DB::table('domain_events')->count())->toBe(0)
        ->and(DB::scalar('select has_function_privilege(?, ?, ?)', [Roles::RETENTION, $function, 'execute']))->toBeFalse()
        ->and(DB::scalar('select prosecdef from pg_proc where oid = ?::regprocedure', [$function]))->toBeTrue();
});
