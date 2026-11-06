<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\Internal\ConsumerFailed;
use App\Domain\Events\StartFrom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\Actions\Counter;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Events\RecordingConsumer;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\TestEvent;
use Tests\Support\Events\TestEvents;

// Konzumenti čtou jen commitnuté události pod hranicí nejstarší rozpracované transakce,
// proto tyhle testy běží bez obalující transakce (ADR 0038).
uses(CleanDatabase::class);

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

/**
 * Jen testovací konzument: produkční konzumenti (exekutor návrhů) by počty zpracovaných událostí měnili.
 */
function consume(): int
{
    return (new EventConsumers([new RecordingConsumer], app(EventLog::class)))->run();
}

/**
 * @return list<mixed> hodnoty testovacích událostí v pořadí, v jakém je konzument zpracoval
 */
function processedValues(): array
{
    return array_column(array_filter(RecordingConsumer::$processed, fn (array $event) => $event['test']), 'value');
}

/**
 * Jako by odklad po selhání vypršel.
 */
function retryNow(): void
{
    DB::connection(Connections::OWNER)->update("update event_consumers set retry_at = null where name = 'test.recording'");
    DB::connection(Connections::OWNER)->update("update event_consumer_blocks set retry_at = now() - interval '1 second' where consumer = 'test.recording' and status = 'retrying'");
}

function seqOfValue(Company $company, int $value): int
{
    return CompanyContext::run($company->id, fn () => (int) DB::table('domain_events')->where('payload->value', (string) $value)->value('seq'));
}

it('konzument zpracuje události všech firem v pořadí, každou jen s RLS její firmy', function () {
    [$a, $b] = Companies::two();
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
    [$a] = Companies::two();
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
    [$a] = Companies::two();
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
    [$a] = Companies::two();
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
    retryNow();
    consume();
    consume();

    expect(processedValues())->toBe([1, 2, 3]);
});

it('zápis konzumenta se commitne s posunem kurzoru, nebo s ním zmizí', function () {
    [$a] = Companies::two();
    foreach ([1, 2, 3] as $value) {
        recordValue($a, $value);
    }
    Exceptions::fake();
    RecordingConsumer::$failOn = 2;
    RecordingConsumer::$effect = function ($event) {
        if ($event->type === 'test.happened') {
            app(Actions::class)->run(Actor::system($event->companyId), new Counter);
        }
    };
    $consumerWrites = fn () => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', Counter::class)->count());

    consume();
    expect($consumerWrites())->toBe(1);

    RecordingConsumer::$failOn = null;
    retryNow();
    consume();
    consume();
    expect($consumerWrites())->toBe(3);
});

it('událost, kterou mezitím zpracoval jiný worker, se znovu nezpracuje', function () {
    [$a] = Companies::two();
    consume();
    recordValue($a, 1);
    recordValue($a, 2);
    $otherWorker = true;
    // Těsně před zámkem konzumenta jiný worker první událost zpracuje a kurzor posune za ni.
    DB::beforeExecuting(function (string $sql) use (&$otherWorker) {
        if ($otherWorker && str_contains($sql, 'pg_try_advisory_xact_lock')) {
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
    [$a] = Companies::two();
    foreach (range(1, 5) as $value) {
        recordValue($a, $value);
    }

    $this->artisan('events:work', ['--once' => true, '--batch' => 2])->assertSuccessful();

    expect(processedValues())->toBe([1, 2, 3, 4, 5]);
});

it('místa událostí napříč firmami vrátí aplikaci jen úzká funkce: pořadí a firma, bez obsahu', function () {
    [$a, $b] = Companies::two();
    $function = 'domain_event_positions(xid8, bigint, integer)';

    $positions = DB::select("select * from domain_event_positions('0', 0, 100)");

    expect(array_keys((array) $positions[0]))->toBe(['tx_id', 'seq', 'company_id'])
        ->and(array_column($positions, 'company_id'))->toBe([$a->id, $b->id])
        ->and(DB::table('domain_events')->count())->toBe(0)
        ->and(DB::scalar('select has_function_privilege(?, ?, ?)', [Roles::RETENTION, $function, 'execute']))->toBeFalse()
        ->and(DB::scalar('select prosecdef from pg_proc where oid = ?::regprocedure', [$function]))->toBeTrue();
});

it('kurzor z jiného clusteru selže nahlas, místo aby tiše přeskočil události', function () {
    Companies::two();
    consume();
    // Jako po logické obnově do nového clusteru: kurzor nese transakci, která tu ještě nebyla.
    DB::connection(Connections::OWNER)->update(<<<'SQL'
        update event_consumers set last_tx_id = (pg_snapshot_xmax(pg_current_snapshot())::text::numeric + 1000)::text::xid8
        where name = 'test.recording'
        SQL);

    expect(fn () => consume())->toThrow(QueryException::class, 'cursor from another cluster');
});

it('na vadné události konzument čeká s rostoucím odkladem a nahlásí jen první selhání', function () {
    [$a] = Companies::two();
    recordValue($a, 1);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $state = fn () => DB::connection(Connections::OWNER)->selectOne(
        "select failures, failed_seq, extract(epoch from retry_at - updated_at)::float as backoff from event_consumer_blocks where consumer = 'test.recording'",
    );

    consume();
    expect($state())->toMatchObject(['failures' => 1, 'failed_seq' => seqOfValue($a, 1), 'backoff' => 1.0]);

    // Během odkladu se nic nezkouší (odklad prodloužený, ať test nezávisí na rychlosti stroje).
    DB::connection(Connections::OWNER)->update("update event_consumer_blocks set retry_at = now() + interval '1 hour' where consumer = 'test.recording'");
    expect(consume())->toBe(0)
        ->and($state()->failures)->toBe(1);

    retryNow();
    consume();
    expect($state()->failures)->toBe(2)
        ->and($state()->backoff)->toBe(2.0);
    Exceptions::assertReportedCount(1);

    RecordingConsumer::$failOn = null;
    retryNow();
    consume();
    expect(processedValues())->toBe([1])
        ->and($state())->toBeNull();
});

it('konzumenta, kterého právě pouští jiný worker, druhý worker přeskočí', function () {
    [$a] = Companies::two();
    consume();
    recordValue($a, 1);
    $owner = DB::connection(Connections::OWNER);
    $lock = "hashtextextended('event_consumer:test.recording', 0)";
    $owner->select("select pg_advisory_lock({$lock})");

    try {
        expect(consume())->toBe(0);
    } finally {
        $owner->select("select pg_advisory_unlock({$lock})");
    }

    expect(consume())->toBe(1)
        ->and(processedValues())->toBe([1]);
});

it('během zpracování události vidí ostatní konzumenti novější události', function () {
    [$a] = Companies::two();
    consume();
    recordValue($a, 1);
    $seen = null;
    RecordingConsumer::$effect = function ($event) use ($a, &$seen) {
        if ($event->is(TestEvent::class) && $seen === null) {
            $newer = recordAsOwner(DB::connection(Connections::OWNER), $a, 2);
            $positions = DB::connection(Connections::LOG)->select("select seq from domain_event_positions('0', 0, 1000)");
            $seen = in_array($newer, array_column($positions, 'seq'), true);
        }
    };

    consume();
    consume();

    expect($seen)->toBeTrue()
        ->and(processedValues())->toBe([1, 2]);
});

it('nový konzument začne od začátku logu, nebo až od teď', function (StartFrom $start, array $expected) {
    [$a] = Companies::two();
    recordValue($a, 1);
    RecordingConsumer::$startsAt = $start;

    consume();
    recordValue($a, 2);
    consume();

    expect(processedValues())->toBe($expected);
})->with([
    'od začátku' => [StartFrom::Beginning, [1, 2]],
    'od teď' => [StartFrom::Now, [2]],
]);

it('odklad po tisících selhání zápisu odložené firmy nepřeteče', function () {
    [$a] = Companies::two();
    consume();
    recordValue($a, 1);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    DB::beforeExecuting(function (string $sql) {
        if (str_contains($sql, 'select event_consumer_block_insert')) {
            throw new RuntimeException('Odložení není dostupné.');
        }
    });
    consume();
    $owner = DB::connection(Connections::OWNER);
    $owner->update("update event_consumers set failures = 2000, retry_at = null where name = 'test.recording'");
    consume();
    expect($owner->selectOne("select failures, extract(epoch from retry_at - updated_at)::float as backoff from event_consumers where name = 'test.recording'"))
        ->toMatchObject(['failures' => 2001, 'backoff' => 900.0]);
    Exceptions::assertReportedCount(2);
});

it('když nejde zapsat ani selhání, worker nespadne a obojí nahlásí', function () {
    [$a] = Companies::two();
    consume();
    recordValue($a, 1);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    DB::beforeExecuting(function (string $sql) {
        if (str_contains($sql, 'update event_consumers c')) {
            throw new RuntimeException('Zápis selhání se nepovedl.');
        }
    });

    expect(consume())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Zápis selhání se nepovedl.');
    Exceptions::assertReported(ConsumerFailed::class);
});

it('po opakovaném selhání izoluje firmu a po opravě jí události přehraje v pořadí', function () {
    [$a, $b] = Companies::two();
    consume();
    recordValue($a, 1);
    recordValue($b, 2);
    recordValue($a, 3);
    recordValue($b, 4);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    RecordingConsumer::$effect = function ($event) {
        if ($event->is(TestEvent::class)) {
            app(Actions::class)->run(Actor::system($event->companyId), new Counter);
        }
    };
    consume();
    retryNow();
    consume();
    retryNow();
    consume();

    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $blocked = $runner->blocked();
    expect(processedValues())->toBe([2, 4])->and($blocked)->toHaveCount(1)
        ->and($blocked[0]->company_id)->toBe($a->id)
        ->and($blocked[0]->failed_seq)->toBe(seqOfValue($a, 1));
    expect(CompanyContext::run($a->id, fn () => DB::table('event_consumer_blocks')->count()))->toBe(1)
        ->and(CompanyContext::run($b->id, fn () => DB::table('event_consumer_blocks')->count()))->toBe(0)
        ->and(DB::table('event_consumer_blocks')->count())->toBe(0);
    $this->artisan('events:blocked')->assertSuccessful()->expectsOutputToContain($a->id);
    Exceptions::assertReportedCount(2);

    RecordingConsumer::$failOn = null;
    $this->artisan('events:retry', ['consumer' => 'test.recording', 'company' => $a->id])->assertSuccessful();
    expect(consume())->toBeGreaterThan(0);
    consume();
    expect(processedValues())->toBe([2, 4, 1, 3])->and($runner->blocked())->toBe([]);
    $effectCount = fn ($company) => CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', Counter::class)->count());
    expect($effectCount($a))->toBe(2)->and($effectCount($b))->toBe(2);
    consume();
    expect(processedValues())->toBe([2, 4, 1, 3]);
});

it('opakované selhání odložené firmy nevytváří další upozornění ani nebrání jiné firmě', function () {
    [$a, $b] = Companies::two();
    consume();
    recordValue($a, 1);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    consume();
    retryNow();
    consume();
    retryNow();
    consume();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    for ($i = 0; $i < 3; $i++) {
        retryNow();
        consume();
    }
    recordValue($b, 2);
    consume();
    expect(processedValues())->toBe([2])->and($runner->blocked())->toHaveCount(1);
    Exceptions::assertReportedCount(2);
});

it('odložené události a opakování jiné firmy nejsou dostupné přes firemní RLS', function () {
    [$a, $b] = Companies::two();
    consume();
    recordValue($a, 1);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    consume();
    retryNow();
    consume();
    retryNow();
    consume();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    expect($runner->retry('test.recording', $b->id))->toBeFalse()
        ->and($runner->retry('not.registered', $a->id))->toBeFalse()
        ->and(CompanyContext::run($b->id, fn () => DB::table('event_consumer_blocks')->count()))->toBe(0);
});

it('další vadná událost odložené firmy vytvoří jen jedno nové upozornění', function () {
    [$company] = Companies::two();
    consume();
    recordValue($company, 1);
    recordValue($company, 3);
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    consume();
    retryNow();
    consume();
    retryNow();
    consume();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    RecordingConsumer::$failOn = 3;
    $runner->retry('test.recording', $company->id);
    consume();
    consume();
    expect(processedValues())->toBe([1])->and($runner->blocked()[0]->failed_seq)->toBe(seqOfValue($company, 3));
    Exceptions::assertReportedCount(3);
    retryNow();
    consume();
    Exceptions::assertReportedCount(3);
});

it('odložená pozice nemůže ukazovat na událost jiné firmy', function () {
    [$a, $b] = Companies::two();
    consume();
    recordValue($b, 9);
    $otherSeq = seqOfValue($b, 9);
    expect(fn () => CompanyContext::run($a->id, fn () => DB::select(
        "select event_consumer_block_insert(?::uuid, ?, '0'::xid8, 0, ?)", [(string) Str::uuid7(), 'test.recording', $otherSeq],
    )))->toThrow(QueryException::class);
});
