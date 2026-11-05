<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\Actions\Counter;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Events\RecordingConsumer;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\TestEvents;

uses(CleanDatabase::class);

beforeEach(fn () => TestEvents::register());

it('souběžní workeři přehrají odloženou událost jen jednou', function () {
    [$company] = Companies::two();
    $consumer = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $consumer->run();
    app(Actions::class)->run(Actor::system($company->id), new RecordTestEvent(1));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $consumer->run();
    expect($consumer->retry('test.recording', $company->id))->toBeTrue();
    $script = <<<'SCRIPT'
        Tests\Support\Events\TestEvents::register();
        Tests\Support\Events\RecordingConsumer::$effect = function ($event) {
            if ($event->is(Tests\Support\Events\TestEvent::class)) {
                app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($event->companyId), new Tests\Support\Actions\Counter);
            }
        };
        (new App\Domain\Events\EventConsumers([new Tests\Support\Events\RecordingConsumer], app(App\Domain\Events\EventLog::class)))->run();
        SCRIPT;
    $processes = [AppProcess::start($script), AppProcess::start($script)];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }
    expect(CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', Counter::class)->count()))->toBe(1)
        ->and($consumer->blocked())->toBe([]);
});

it('provozní funkce poskytuje jen technický stav bez obsahu a není veřejná', function () {
    [$company] = Companies::two();
    $consumer = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $consumer->run();
    app(Actions::class)->run(Actor::system($company->id), new RecordTestEvent(1));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $consumer->run();
    $function = 'event_consumer_block_positions(text,boolean,integer,integer)';
    $rows = $consumer->blocked();
    expect($consumer->blocked(1, 1))->toBe([])
        ->and(array_keys((array) $rows[0]))->toBe(['id', 'company_id', 'consumer', 'failed_seq', 'failures', 'retry_at', 'event_id', 'status'])
        ->and(DB::scalar('select has_function_privilege(?, ?, ?)', [Roles::RETENTION, $function, 'execute']))->toBeFalse()
        ->and(DB::scalar('select prosecdef from pg_proc where oid = ?::regprocedure', [$function]))->toBeTrue();
});

it('kurzor odložené firmy z jiného clusteru nesmaže ani neposune', function () {
    [$company] = Companies::two();
    $consumer = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $consumer->run();
    app(Actions::class)->run(Actor::system($company->id), new RecordTestEvent(1));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $consumer->run();
    DB::connection(Connections::OWNER)->update(<<<'SQL'
        update event_consumer_blocks set retry_at = now() - interval '1 second',
            last_tx_id = (pg_snapshot_xmax(pg_current_snapshot())::text::numeric + 1000)::text::xid8
        SQL);
    RecordingConsumer::$failOn = null;
    $consumer->run();
    expect($consumer->blocked())->toHaveCount(1)->and(RecordingConsumer::$processed)->toHaveCount(2);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'cursor from another cluster'));
});

it('při souběhu o zámek vyčká a zapíše selhání přehrávání', function () {
    [$company] = Companies::two();
    $consumer = new EventConsumers([new RecordingConsumer], app(EventLog::class));
    $consumer->run();
    app(Actions::class)->run(Actor::system($company->id), new RecordTestEvent(1));
    Exceptions::fake();
    RecordingConsumer::$failOn = 1;
    $consumer->run();
    $owner = DB::connection(Connections::OWNER);
    $owner->update("update event_consumer_blocks set retry_at = now() - interval '1 second'");
    $signal = sys_get_temp_dir().'/consumer-lock-'.bin2hex(random_bytes(12));
    $script = <<<'SCRIPT'
        Tests\Support\Events\TestEvents::register();
        Tests\Support\Events\RecordingConsumer::$failOn = 1;
        Illuminate\Support\Facades\DB::statement("set application_name = 'consumer-failure-lock-test'");
        Illuminate\Support\Facades\DB::beforeExecuting(function (string $sql) use ($argv) {
            if (str_starts_with($sql, 'select pg_advisory_xact_lock')) {
                touch($argv[1].'.ready');
                $deadline = microtime(true) + 10;
                while (! file_exists($argv[1].'.go') && microtime(true) < $deadline) {
                    usleep(10000);
                    clearstatcache();
                }
            }
        });
        (new App\Domain\Events\EventConsumers([new Tests\Support\Events\RecordingConsumer], app(App\Domain\Events\EventLog::class)))->run();
        SCRIPT;
    $process = AppProcess::start($script, [$signal]);
    $lock = "hashtextextended('event_consumer:test.recording', 0)";
    $locked = false;
    try {
        $deadline = microtime(true) + 10;
        while (! file_exists($signal.'.ready') && $process->isRunning() && microtime(true) < $deadline) {
            usleep(10000);
            clearstatcache();
        }
        expect(file_exists($signal.'.ready'))->toBeTrue();
        $owner->select("select pg_advisory_lock({$lock})");
        $locked = true;
        touch($signal.'.go');
        AppProcess::waitUntilBlocked('consumer-failure-lock-test', 1, [$process]);
        $owner->select("select pg_advisory_unlock({$lock})");
        $locked = false;
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
            ->and($consumer->blocked()[0]->failures)->toBe(2);
    } finally {
        if ($locked) {
            $owner->select("select pg_advisory_unlock({$lock})");
        }
        AppProcess::stop([$process]);
        @unlink($signal.'.ready');
        @unlink($signal.'.go');
    }
});
