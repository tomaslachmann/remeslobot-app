<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;
use Tests\Support\Queue\InterruptedTurn;

uses(CistaDatabaze::class);

/**
 * `retry_after` v procesech workeru tohoto testu (sekundy); skutečné hodnoty jsou v config/queue.php.
 * Timeout workeru (o sekundu kratší) musí být delší než jeho čekání na prázdné frontě (3 s),
 * jinak ho Laravel při čekání ukončí.
 */
const WORKER_TEST_RETRY_AFTER = 5;

/**
 * Worker fronty `assistant` tak, jak běží v docker-compose (`workers:run`), jen se zkrácenými
 * časy, aby test nečekal minuty. Fake model má jednu připravenou odpověď: druhé volání by
 * se zaznamenalo v `model_calls`.
 */
function runAssistantWorker(): Process
{
    $script = <<<'PHP'
        config([
            'queue.connections.database.retry_after' => (int) $argv[1],
            'queue.workers.reserve' => 1,
            'queue.workers.queues.assistant.timeout' => (int) $argv[1] - 1,
        ]);
        App\Domain\Ai\FakeModel::swap([App\Domain\Ai\Reply::withText('Dobrý den, tady Bára, AI asistentka.')]);
        exit(Illuminate\Support\Facades\Artisan::call('workers:run', ['queue' => 'assistant', '--stop-when-empty' => true]));
        PHP;

    return AppProcess::run($script, [(string) WORKER_TEST_RETRY_AFTER]);
}

function turnStep(string $step): mixed
{
    return Cache::store('database')->get(InterruptedTurn::step('turn-1', $step));
}

it('worker po restartu pokračuje v rozpracovaném tahu bez druhého volání modelu', function () {
    [$company] = Firmy::dve();
    config(['queue.default' => 'database']);
    dispatch(new InterruptedTurn($company->id, 'turn-1'));
    $queued = fn () => DB::connection(Connections::OWNER)->table('queue_jobs')->count();

    $killed = runAssistantWorker();
    $killedAt = time();

    expect($killed->hasBeenSignaled() && $killed->getTermSignal() === SIGKILL)->toBeTrue('Worker měl spadnout uprostřed nástroje: '.$killed->getErrorOutput())
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(turnStep('model_reply'))->toBe(ModelCallRecords::all()->first()->id)
        ->and(turnStep('tool_result'))->toBeNull()
        ->and($queued())->toBe(1);

    // Než uplyne retry_after, další worker rozpracovaný tah nevezme: nikdy neběží dvakrát vedle sebe.
    $early = runAssistantWorker();

    expect($early->isSuccessful())->toBeTrue($early->getErrorOutput())
        ->and(turnStep('tool_result'))->toBeNull()
        ->and($queued())->toBe(1);

    sleep(max(0, $killedAt + WORKER_TEST_RETRY_AFTER + 1 - time()));
    $resumed = runAssistantWorker();

    expect($resumed->isSuccessful())->toBeTrue($resumed->getErrorOutput())
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(turnStep('tool_result'))->toBeTrue()
        ->and($queued())->toBe(0)
        ->and(DB::connection(Connections::OWNER)->table('failed_jobs')->count())->toBe(0);
});
