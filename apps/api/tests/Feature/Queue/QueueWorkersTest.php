<?php

use App\Support\Queue\QueueWorkers;
use Illuminate\Contracts\Queue\ShouldQueue;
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

it('volání modelu skončí timeoutem dřív než tah, ve kterém běží', function () {
    expect(config()->integer('ai.anthropic.timeout'))->toBeLessThan(app(QueueWorkers::class)->worker('assistant')->timeout);
});

it('worker každé fronty má timeout s rezervou kratší než retry_after', function () {
    $workers = app(QueueWorkers::class);

    expect($workers->queues())->toBe(['assistant', 'watcher', 'default']);
    foreach ($workers->queues() as $queue) {
        $worker = $workers->worker($queue);

        expect($worker->connection)->toBe('database')
            ->and($worker->backoff)->not->toBeEmpty()
            ->and($worker->timeout + config()->integer('queue.workers.reserve'))->toBeLessThanOrEqual($workers->retryAfter());
    }
});

it('worker odmítne frontu, jejíž timeout se do retry_after nevejde', function () {
    config(['queue.workers.queues.assistant.timeout' => 600]);

    expect(fn () => app(QueueWorkers::class)->worker('assistant'))
        ->toThrow(LogicException::class, 'Worker fronty assistant má timeout 600 s');
});

it('worker neznámé fronty nenaběhne', function () {
    expect(fn () => $this->artisan('workers:run', ['queue' => 'reports']))
        ->toThrow(InvalidArgumentException::class, 'Fronta reports nemá worker; známé fronty: assistant, watcher, default.');
});

it('worker zpracuje joby své fronty s jejím nastavením a skončí, když je prázdná', function () {
    config(['queue.default' => 'database']);
    // Dva joby: worker, který skončí po prvním (třeba kvůli limitu paměti), frontu nevyprázdní.
    dispatch((new ShortJob)->onQueue('watcher'));
    dispatch((new ShortJob)->onQueue('watcher'));
    dispatch((new ShortJob)->onQueue('default'));
    // Limit paměti workeru nepočítá paměť, kterou proces testů zabral před ním (#372).
    InProcessWorker::swap($this->app);

    $this->artisan('workers:run', ['queue' => 'watcher', '--sleep' => 0, '--stop-when-empty' => true])->assertSuccessful();

    expect(DB::table('queue_jobs')->pluck('queue')->all())->toBe(['default']);
});
