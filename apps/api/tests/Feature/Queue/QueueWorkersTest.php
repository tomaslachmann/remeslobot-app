<?php

use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Exports\BuildExport;
use App\Support\Queue\QueueWorkers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Queue\InProcessWorker;
use Tests\Support\Queue\JobTimeouts;
use Tests\Support\Queue\OverlongJob;
use Tests\Support\Queue\ShortJob;

it('žádný job aplikace nemá timeout, se kterým by ho fronta pustila podruhé', function () {
    expect(JobTimeouts::violations(JobTimeouts::applicationJobs()))->toBe([]);
});

it('job s timeoutem delším než retry_after test odmítne', function () {
    $violations = JobTimeouts::violations([OverlongJob::class, ShortJob::class]);

    expect(array_keys($violations))->toBe([OverlongJob::class])
        ->and($violations[OverlongJob::class])->toContain('timeout 600 s');
});

it('job s timeoutem 0 (bez limitu) test odmítne', function () {
    $unlimited = get_class(new class implements ShouldQueue
    {
        public int $timeout = 0;
    });

    expect(JobTimeouts::violations([$unlimited]))->toHaveKey($unlimited);
});

it('volání modelu skončí timeoutem dřív než tah, ve kterém běží, ve frontě každého režimu', function () {
    $workers = app(QueueWorkers::class);

    foreach (app(TurnModes::class)->all() as $mode) {
        expect(config()->integer('ai.anthropic.timeout'))->toBeLessThan($workers->worker($mode->queue())->timeout, "Fronta {$mode->queue()} režimu {$mode->name()}");
    }
});

it('worker každé fronty má timeout s rezervou kratší než retry_after', function () {
    $workers = app(QueueWorkers::class);

    expect($workers->queues())->toBe(['assistant', 'watcher', 'default', 'exports']);
    foreach ($workers->queues() as $queue) {
        $worker = $workers->worker($queue);

        expect($worker->connection)->toBe($queue === 'exports' ? 'database_exports' : 'database')
            ->and($worker->backoff)->not->toBeEmpty()
            ->and($worker->timeout + config()->integer('queue.workers.reserve'))->toBeLessThanOrEqual($workers->retryAfter($queue));
    }
});

it('rezervace exportu vydrží i po vypršení rezervace tahu a po pádu se export uvolní', function () {
    $workers = app(QueueWorkers::class);
    $worker = $workers->worker(BuildExport::QUEUE);
    $job = new BuildExport('company', 'export');
    expect($worker->timeout)->toBeGreaterThan($workers->retryAfter('assistant'))
        ->and($job->queue)->toBe($worker->queue);

    // Jako v provozu: zařazuje se výchozím spojením, rezervuje spojením workeru exportů.
    Queue::connection('database')->pushOn($job->queue, $job);
    $queue = Queue::connection($worker->connection);
    $first = $queue->pop($worker->queue);
    expect($first)->not->toBeNull()
        ->and($first?->payload()['timeout'])->toBeNull();

    $this->travel($worker->timeout)->seconds();
    expect($queue->pop($worker->queue))->toBeNull();

    $this->travel($workers->retryAfter($worker->queue) - $worker->timeout + 1)->seconds();
    $again = $queue->pop($worker->queue);
    expect($again?->getJobId())->toBe($first?->getJobId())
        ->and($again?->attempts())->toBe(2);
    $again?->delete();
});

it('worker odmítne frontu, jejíž timeout se do retry_after nevejde', function () {
    config(['queue.workers.queues.assistant.timeout' => 600]);

    expect(fn () => app(QueueWorkers::class)->worker('assistant'))
        ->toThrow(LogicException::class, 'Worker fronty assistant má timeout 600 s');
});

it('worker neznámé fronty nenaběhne', function () {
    expect(fn () => $this->artisan('workers:run', ['queue' => 'reports']))
        ->toThrow(InvalidArgumentException::class, 'Fronta reports nemá worker; známé fronty: assistant, watcher, default, exports.');
});

it('worker zpracuje joby své fronty s jejím nastavením a skončí, když je prázdná', function () {
    config(['queue.default' => 'database']);
    // Dva joby: worker, který skončí po prvním (třeba kvůli limitu paměti), frontu nevyprázdní.
    dispatch((new ShortJob)->onQueue('watcher'));
    dispatch((new ShortJob)->onQueue('watcher'));
    dispatch((new ShortJob)->onQueue('default'));
    // Limit paměti workeru nepočítá paměť, kterou proces testů zabral před ním (#372).
    InProcessWorker::swap($this->app);
    $stopped = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stopped) {
        $stopped = $event;
    });
    // Pojistka: worker, který na prázdné frontě nekončí, by běžel do --max-time a pak prošel.
    // Správný skončí už na prvním WorkerIdle, rozbitý dostane na druhém pokyn skončit.
    $idle = 0;
    Event::listen(WorkerIdle::class, function () use (&$idle) {
        if (++$idle > 1) {
            app('queue.worker')->shouldQuit = true;
        }
    });
    // Jako produkční worker zahodí scoped instance před každým jobem (resetScope).
    $this->app->scoped('test.job-scope', fn () => new stdClass);
    $scopes = [];
    Event::listen(JobProcessing::class, function () use (&$scopes) {
        $scopes[] = app('test.job-scope');
    });

    $this->artisan('workers:run', ['queue' => 'watcher', '--sleep' => 0, '--stop-when-empty' => true])->assertSuccessful();

    $settings = app(QueueWorkers::class)->worker('watcher');
    expect(DB::table('queue_jobs')->pluck('queue')->all())->toBe(['default'])
        ->and($stopped)->toBeInstanceOf(WorkerStopping::class)
        ->and($stopped?->reason)->toBe(WorkerStopReason::QueueEmpty)
        ->and($stopped?->jobsProcessed)->toBe(2)
        ->and($scopes)->toHaveCount(2)
        ->and($scopes[0])->not->toBe($scopes[1])
        ->and($stopped?->workerOptions?->timeout)->toBe($settings->timeout)
        ->and($stopped?->workerOptions?->maxTries)->toBe($settings->tries)
        ->and(array_map(intval(...), explode(',', (string) $stopped?->workerOptions?->backoff)))->toBe($settings->backoff);
});
