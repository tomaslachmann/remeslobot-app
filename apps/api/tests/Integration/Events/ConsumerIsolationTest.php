<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Events\RecordingConsumer;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\TestEvents;

uses(CleanDatabase::class);

beforeEach(fn () => TestEvents::register());

it('odloží první chybu hned a v téže dávce zpracuje další firmu bez technických akcí', function () {
    [$a, $b] = Companies::two();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $runner->run();
    app(Actions::class)->run(Actor::system($a->id), new RecordTestEvent(1));
    app(Actions::class)->run(Actor::system($b->id), new RecordTestEvent(2));
    $count = fn () => CompanyContext::run($a->id, fn () => DB::table('action_invocations')->count());
    $before = $count();
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $runner->run();
    expect(array_column(array_filter(RecordingConsumer::$processed, fn ($event) => $event['test']), 'value'))->toBe([2])
        ->and($runner->blocked()[0]->failures)->toBe(1)
        ->and($runner->blocked()[0]->status)->toBe('retrying')
        ->and($count())->toBe($before);
    expect(DB::scalar('select has_table_privilege(?, ?, ?)', [Roles::APP, 'event_consumer_blocks', 'insert']))->toBeFalse();
    expect(fn () => DB::connection(Connections::OWNER)->update("update event_consumer_blocks set status = 'unknown'"))
        ->toThrow(QueryException::class, 'event_consumer_blocks_status_check');
});

it('při chybě uložení odkladu zachová odklad globálního pokusu a po opravě pokračuje', function () {
    [$a, $b] = Companies::two();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $runner->run();
    app(Actions::class)->run(Actor::system($a->id), new RecordTestEvent(1));
    app(Actions::class)->run(Actor::system($b->id), new RecordTestEvent(2));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $reject = true;
    DB::beforeExecuting(function (string $sql) use (&$reject) {
        if ($reject && str_contains($sql, 'select event_consumer_block_insert')) {
            throw new RuntimeException('Technical state unavailable');
        }
    });
    expect($runner->run())->toBe(0);
    $owner = DB::connection(Connections::OWNER);
    expect($owner->selectOne("select failures, retry_at is not null as delayed from event_consumers where name = 'test.recording'"))
        ->toMatchObject(['failures' => 1, 'delayed' => true]);
    $owner->update("update event_consumers set retry_at = now() + interval '1 hour' where name = 'test.recording'");
    expect($runner->run())->toBe(0);
    Exceptions::assertReportedCount(2);
    $reject = false;
    $owner->update("update event_consumers set retry_at = null where name = 'test.recording'");
    $runner->run();
    expect(array_column(array_filter(RecordingConsumer::$processed, fn ($event) => $event['test']), 'value'))->toBe([2])
        ->and($runner->blocked())->toHaveCount(1);
});

it('technickou chybu před načtením události odkládá a po limitu zastaví bez zahlcení logu', function () {
    [$a] = Companies::two();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $runner->run();
    app(Actions::class)->run(Actor::system($a->id), new RecordTestEvent(1));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $runner->run();
    $owner = DB::connection(Connections::OWNER);
    $owner->update(<<<'SQL'
        update event_consumer_blocks set retry_at = now() - interval '1 second',
            last_tx_id = (pg_snapshot_xmax(pg_current_snapshot())::text::numeric + 1000)::text::xid8
        SQL);
    $runner->run();
    expect($runner->blocked()[0]->failures)->toBe(2);
    $owner->update("update event_consumer_blocks set retry_at = now() - interval '1 second'");
    $runner->run();
    expect($runner->blocked()[0]->status)->toBe('stopped')
        ->and($runner->blocked()[0]->retry_at)->toBeNull();
    $runner->run();
    Exceptions::assertReportedCount(3);
});

it('zaznamená selhání opakování i když jiný worker mezitím posunul globální kurzor', function () {
    [$a, $b] = Companies::two();
    $runner = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $runner->run();
    app(Actions::class)->run(Actor::system($a->id), new RecordTestEvent(1));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $runner->run();
    app(Actions::class)->run(Actor::system($b->id), new RecordTestEvent(2));
    $owner = DB::connection(Connections::OWNER);
    $owner->update("update event_consumer_blocks set retry_at = now() - interval '1 second'");
    $advance = true;
    DB::beforeExecuting(function (string $sql) use (&$advance, $owner) {
        if ($advance && str_starts_with($sql, 'select pg_advisory_xact_lock')) {
            $advance = false;
            $owner->update(<<<'SQL'
                update event_consumers c set last_tx_id = e.tx_id, last_seq = e.seq
                from domain_events e where c.name = 'test.recording' and e.payload->>'value' = '2'
                SQL);
        }
    });
    $runner->run();
    expect($advance)->toBeFalse()->and($runner->blocked()[0]->failures)->toBe(2);
    Exceptions::assertReportedCount(1);
});
