<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\AssistantWorker;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

/** `retry_after` v procesech workeru tohoto testu (sekundy); skutečné hodnoty jsou v config/queue.php. */
const WORKER_TEST_RETRY_AFTER = 3;

it('worker po restartu pokračuje v rozpracovaném tahu bez druhého volání modelu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    config(['queue.default' => 'database']);
    dispatch(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer));
    $queued = fn () => DB::connection(Connections::OWNER)->table('queue_jobs')->count();

    $killed = AssistantWorker::run('worker-killed', 'kill', WORKER_TEST_RETRY_AFTER);
    $killedAt = time();

    expect($killed->hasBeenSignaled() && $killed->getTermSignal() === SIGKILL)->toBeTrue('Worker měl spadnout uprostřed nástroje: '.$killed->getErrorOutput())
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute'])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['running'])
        ->and($queued())->toBe(1);

    // Než uplyne retry_after, další worker rozpracovaný tah nevezme: nikdy neběží dvakrát vedle sebe.
    $early = AssistantWorker::run('worker-early', 'idle', WORKER_TEST_RETRY_AFTER);

    expect($early->isSuccessful())->toBeTrue($early->getErrorOutput())
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute'])
        ->and($queued())->toBe(1);

    sleep(max(0, $killedAt + WORKER_TEST_RETRY_AFTER + 1 - time()));
    $resumed = AssistantWorker::run('worker-resumed', 'finish', WORKER_TEST_RETRY_AFTER);
    $calls = ModelCallRecords::all();

    // Obnovený tah volá model jen jednou, a to s výsledkem nástroje z rozhovoru prvního volání.
    expect($resumed->isSuccessful())->toBeTrue($resumed->getErrorOutput())
        ->and($calls)->toHaveCount(2)
        ->and(array_column(json_decode($calls[1]->request, true)['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply', 'proposal'])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done'])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and($queued())->toBe(0)
        ->and(DB::connection(Connections::OWNER)->table('failed_jobs')->count())->toBe(0);
});
