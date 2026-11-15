<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\AssistantWorker;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

/**
 * `retry_after` v procesech workeru tohoto testu (sekundy); skutečné hodnoty jsou v config/queue.php.
 * 3 s dávají workeru „early“ okno, proti kterému práce zabitého jobu měřeně zabere 0,07–0,31 s
 * (nejmenší rezerva ~1,2–1,7 s), a z téže hodnoty plyne timeout jobu `retry_after - 1`: neměnit naslepo.
 */
const WORKER_TEST_RETRY_AFTER = 3;

it('worker po restartu pokračuje v rozpracovaném tahu bez druhého volání modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    config(['queue.default' => 'database']);
    dispatch(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer));
    $owner = DB::connection(Connections::OWNER);
    $queued = fn () => $owner->table('queue_jobs')->count();

    // Worker „early“ se zavede předem a frontu přečte až po pádu prvního: jeho start pod zátěží
    // tak nespotřebuje okno do retry_after.
    $owner->select('select pg_advisory_lock(?)', [AssistantWorker::START_LOCK]);
    try {
        $early = AssistantWorker::startHeld('worker-early', 'idle', WORKER_TEST_RETRY_AFTER);
        AppProcess::waitUntilBlocked('worker-early', 1, [$early]);
        $killed = AssistantWorker::run('worker-killed', 'kill', WORKER_TEST_RETRY_AFTER);
        $redeliveredAt = (int) $owner->table('queue_jobs')->value('reserved_at') + WORKER_TEST_RETRY_AFTER;
    } finally {
        $owner->select('select pg_advisory_unlock(?)', [AssistantWorker::START_LOCK]);
    }

    expect($killed->hasBeenSignaled() && $killed->getTermSignal() === SIGKILL)->toBeTrue('Worker měl spadnout uprostřed nástroje: '.AppProcess::output($killed))
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute'])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['running']);

    // Než uplyne retry_after, další worker rozpracovaný tah nevezme: nikdy neběží dvakrát vedle sebe.
    // Ověřuje to jen worker, který doběhl dřív, než fronta job znovu vydá.
    $early->wait();
    $earlyDoneAt = time();

    expect($earlyDoneAt)->toBeLessThan($redeliveredAt, 'Worker „early“ doběhl až po retry_after, souběh tak test neověřil.')
        ->and($early->isSuccessful())->toBeTrue(AppProcess::output($early))
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute'])
        ->and($queued())->toBe(1);

    // Obnovený worker běží s `--stop-when-empty`, pustí se tedy, až fronta job vydá (`available_at`,
    // `reserved_at` + `retry_after`) a zámek subjektu vyprší (`expiration`). Ten okamžik test čte
    // z databáze v celých sekundách, jak ho porovnává fronta i zámek, ne pevně od pádu workeru.
    $job = $owner->table('queue_jobs')->sole();
    $lockKey = Cache::store(config()->string('cache.lock_store'))->getStore()->getPrefix().(new SubjectLock($a->id, 'room', $room))->key();
    $lockExpiresAt = (int) $owner->table('cache_locks')->where('key', $lockKey)->sole()->expiration;
    $resumableAt = max((int) $job->available_at, (int) $job->reserved_at + WORKER_TEST_RETRY_AFTER, $lockExpiresAt);
    sleep(max(0, $resumableAt - time()));
    $resumed = AssistantWorker::run('worker-resumed', 'finish', WORKER_TEST_RETRY_AFTER);
    $calls = ModelCallRecords::all();

    // Obnovený tah volá model jednou s výsledkem nástroje z rozhovoru prvního volání a pak jednou vynuceně (#1070).
    expect($resumed->isSuccessful())->toBeTrue(AppProcess::output($resumed))
        ->and($calls)->toHaveCount(3)
        ->and(array_column(json_decode($calls[1]->request, true)['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply', 'model_failure', 'proposal'])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done'])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and($queued())->toBe(0)
        ->and($owner->table('failed_jobs')->count())->toBe(0);
});
