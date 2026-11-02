<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Assistant\TurnFailed;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;

/*
 * Úklid po jobu tahu (review #157): ukončí jen tah, který selhal, v tomtéž pokusu; vypršelý job
 * bez tahu zapíše vstupy jako skončený tah `not_started` s předáním; poslední pojistka běží
 * jen pod zámkem subjektu. Když předání trvale nejde založit, koloběh má strop: tah skončí
 * `handoff_failed` se stopou a logem a místnost se neucpe.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

afterEach(fn () => Turns::repairHandoffs());

const RECOVERY_PHONE = '+420777123456';

const RECOVERY_HANDOFF = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.';

it('úklid ukončí jen tah, který selhal, a jen v tomtéž pokusu; pak pošle job na zprávy, které mezitím přišly', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 2;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Rooms::sms($a, RECOVERY_PHONE, 'A ještě protéká kohoutek.');
    Queue::fake();
    [$turn] = Turns::all($a);
    $recover = fn (string $turnId, int $attempt) => app()->call([new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, $turnId, $attempt), 'handle']);

    // Starší pokus a cizí tah: tah mezitím převzal další job, nesmí skončit.
    $recover($turn->id, 1);
    $recover((string) Str::uuid7(), 2);
    expect(array_column(Turns::all($a), 'state'))->toBe(['running'])
        ->and(Turns::handoffs($a))->toBe([]);
    Queue::assertNothingPushed();

    $recover($turn->id, 2);
    $recover($turn->id, 2);

    expect(array_column(Turns::all($a), 'state'))->toBe(['failed'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'lookup'],
        ])]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('job vyprší ve frontě dřív, než založí tah: vstupy dostane řemeslník jako skončený tah not_started a žádný jiný tah je nezpracuje znovu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $first = Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.');
    $room = (string) $first->roomId;
    Queue::fake();

    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer))->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));
    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $job) => $job->turnId === null && $job->attempt === null);
    $recover = new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer);
    app()->call([$recover, 'handle']);
    app()->call([$recover, 'handle']);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('not_started')->model->toBeNull()
        ->after_input_id->toBeNull()->last_input_id->toBe($first->messageId)
        ->and(Turns::all($a))->toHaveCount(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'not_started', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => RECOVERY_HANDOFF]]);
    Queue::assertNotPushed(RunAssistantTurn::class);

    // Fronta je pořád pozadu a přišel další vstup: druhé předání nese jen ten nový (PROBE 5+6).
    $second = Rooms::sms($a, RECOVERY_PHONE, 'Haló?');
    app()->call([$recover, 'handle']);
    [, $next] = Turns::all($a);

    expect($next)->error->toBe('not_started')->after_input_id->toBe($first->messageId)->last_input_id->toBe($second->messageId)
        ->and(array_column(array_column(Turns::handoffs($a), 'payload'), 'last_input_id'))->toBe([$first->messageId, $second->messageId]);

    FakeModel::swap([Reply::withText('Předám to.')]);
    expect(Turns::run($a, $room))->toBeFalse()
        ->and(Turns::all($a))->toHaveCount(2);
});

it('úklid bez tahu zdravý běžící tah neukončí, jen pošle job, který ho převezme', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Queue::fake();

    app()->call([new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer), 'handle']);

    expect(array_column(Turns::all($a), 'state'))->toBe(['running'])
        ->and(Turns::handoffs($a))->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('když selže i úklid, poslední pojistka čeká na zámek subjektu a pak tah ukončí s jednoduchým předáním', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    [$turn] = Turns::all($a);
    Queue::fake();
    $store = Cache::store(config()->string('cache.lock_store'))->getStore();
    assert($store instanceof LockProvider);
    $held = $store->lock((new SubjectLock($a->id, 'room', $room))->key(), 60);
    $held->get();
    $recover = new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, $turn->id, 1);

    // Zámek drží jiný worker: tah nechá běžet a pošle job, který ho převezme.
    $recover->failed(new RuntimeException('Úklid selhal.'));
    expect(array_column(Turns::all($a), 'state'))->toBe(['running'])
        ->and(Turns::handoffs($a))->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, 1);

    $held->release();
    $recover->failed(new RuntimeException('Úklid selhal.'));

    expect(Turns::all($a)[0])->state->toBe('failed')->error->toBe('retries_exhausted')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: false, key: "turn:{$turn->id}:handoff:last-resort")]);
    Queue::assertPushed(RunAssistantTurn::class, 1);
});

it('předání trvale nejde založit: koloběh má strop, tah skončí handoff_failed se stopou a další vstup založí nový tah', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([Reply::withText('Předám to.'), Reply::withText('Předám to.')]);
    Turns::breakHandoffs();
    Log::spy();

    $runs = 0;
    do {
        $runs++;
        $failed = false;
        try {
            Turns::run($a, $room);
        } catch (TurnFailed) {
            $failed = true;
        }
    } while ($failed && $runs < 20);
    [$turn] = Turns::all($a);

    expect($runs)->toBe(AssistantTurns::HANDOFF_ATTEMPTS)
        ->and($turn)->state->toBe('failed')->error->toBe(AssistantTurns::HANDOFF_FAILED)
        ->and($model->remaining())->toBe(1)
        ->and(Turns::handoffs($a))->toBe([]);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['company_id'] === $a->id && $context['turn_id'] === $turn->id);

    Turns::repairHandoffs();
    $next = Rooms::sms($a, RECOVERY_PHONE, 'Haló?');
    expect(Turns::run($a, $room))->toBeFalse();
    [, $second] = Turns::all($a);

    expect($second)->state->toBe('done')->after_input_id->toBe($turn->last_input_id)->last_input_id->toBe($next->messageId);
});

it('poslední pojistka bez předání tah nechá běžet a pošle job se zpožděním rostoucím s pokusem', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    [$turn] = Turns::all($a);
    Turns::breakHandoffs();
    Queue::fake();
    Log::spy();

    (new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, $turn->id, 1))->failed(new RuntimeException('Úklid selhal.'));

    expect(Turns::all($a)[0]->state)->toBe('running');
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->delay === RecoverAssistantTurn::delayAfter(1));
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['company_id'] === $a->id && $context['turn_id'] === $turn->id);
    expect(RecoverAssistantTurn::delayAfter(1))->toBeLessThan(RecoverAssistantTurn::delayAfter(3))
        ->and(RecoverAssistantTurn::delayAfter(20))->toBe(3600);
});

it('úklid bez tahu, který selže, nechá stopu i pokračování: critical s firmou a job se zpožděním (PROBE 8)', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    Turns::breakHandoffs();
    Queue::fake();
    Log::spy();
    $recover = new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer);

    expect(fn () => app()->call([$recover, 'handle']))->toThrow(RuntimeException::class);
    $recover->failed(new RuntimeException('Předání nejde založit.'));

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->delay === RecoverAssistantTurn::delayAfter(0));
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['company_id'] === $a->id && $context['subject_id'] === $room);

    // Předání je informace, ne podmínka odpovědi: další job vstup zpracuje běžným tahem.
    Turns::repairHandoffs();
    FakeModel::swap([Reply::withText('Předám to.')]);
    expect(Turns::run($a, $room))->toBeFalse()
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});
