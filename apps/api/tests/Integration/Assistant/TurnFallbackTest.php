<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Assistant\TurnHandoff;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tah nikdy nezůstane `running` navždy (V1 review #157) a řemeslník se dozví, co tah nezvládl:
 * předání (otázka s odkazy na vstupy, čekajícími nástroji a kódem důvodu; rozhodnutí
 * zakladatele 2. 11. 2026). Bez heartbeatu: po vyčerpání pokusů jobu, po stropu převzetí,
 * po vypršení jobu ve frontě, při selhání úklidu, odmítnutí odchozích zpráv jako výsledek.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

const FALLBACK_PHONE = '+420777123456';

/** Výchozí persona (Bára, žena): první zpráva kanálu s oznámením AI a šablonou předání. */
const FIRST_HANDOFF = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.';

it('model trvale selhává: po vyčerpání pokusů skončí tah failed, řemeslník dostane předání, zákazník šablonu a další zpráva založí nový tah', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([fn () => throw ModelFailed::because('Bedrock nedostupný.')]);

    // Fronta `sync`: po výjimce zavolá `failed()` jobu, jako fronta po `MaxExceptions`.
    expect(fn () => dispatch(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer)))->toThrow(TurnFailed::class);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('retries_exhausted')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => FIRST_HANDOFF]]);

    Rooms::sms($a, FALLBACK_PHONE, 'Haló?');
    FakeModel::swap([Reply::withText('Předám to.')]);

    expect(Turns::run($a, $room))->toBeFalse();
    [, $next] = Turns::all($a);

    expect($next)->state->toBe('done')->after_input_id->toBe($turn->last_input_id);
});

it('odchozí zprávy šablonu odmítnou: tah to vezme jako výsledek, zaloguje, skončí a místnost se neucpe', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    RecordingOutbound::$rejectWith = 'rejected_hard_limit';
    $model = FakeModel::swap(array_fill(0, 5, Reply::withText('Předám to.')));
    Log::spy();

    expect(Turns::run($a, $room))->toBeFalse();
    [$turn] = Turns::all($a);
    // Předání vzniká dřív než šablona, `customer_notified` říká, že šablona měla odejít.
    expect($turn->state)->toBe('done')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'odmítly') && $context['code'] === 'rejected_hard_limit');

    foreach (['Haló?', 'Je tam někdo?', 'Pořád kape.', 'Zavolám jinam.'] as $text) {
        Rooms::sms($a, FALLBACK_PHONE, $text);
        Turns::run($a, $room);
    }

    expect(array_column(Turns::all($a), 'state'))->toBe(array_fill(0, 5, 'done'))
        ->and($model->remaining())->toBe(0)
        ->and(Turns::handoffs($a))->toHaveCount(5);
});

it('po stropu převzetí tah skončí, i když se failed() jobu nezavolal: předá čekající nástroj a model ani nástroj znovu nevolá', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Je volno ve čtvrtek?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup'), Reply::withText('Tohle se nezavolá.')]);
    LookupTool::$crashes = 100;

    foreach (range(1, AssistantTurns::MAX_ATTEMPTS) as $attempt) {
        expect(fn () => Turns::run($a, $room))->toThrow(RuntimeException::class, 'uprostřed nástrojů');
    }
    expect(Turns::run($a, $room))->toBeFalse();
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('resume_limit')->attempts->toBe(AssistantTurns::MAX_ATTEMPTS + 1)
        ->and($model->prompts())->toHaveCount(1)
        ->and(LookupTool::$runs)->toHaveCount(AssistantTurns::MAX_ATTEMPTS)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'resume_limit', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'lookup'],
        ])])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => FIRST_HANDOFF]]);
});

it('úklid ukončí jen tah, který selhal, a jen v tomtéž pokusu; pak pošle job na zprávy, které mezitím přišly', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 2;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Rooms::sms($a, FALLBACK_PHONE, 'A ještě protéká kohoutek.');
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

it('job vyprší ve frontě dřív, než založí tah: řemeslník dostane předání vstupů a nový job místnost zpracuje, jednou na tytéž vstupy', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $message = Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.');
    $room = (string) $message->roomId;
    Queue::fake();

    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer))->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));
    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $job) => $job->turnId === null && $job->attempt === null);
    $recover = new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer);
    app()->call([$recover, 'handle']);
    app()->call([$recover, 'handle']);

    expect(Turns::all($a))->toBe([])
        ->and(Turns::handoffs($a))->toEqual([Turns::inputsHandoff(null, (string) $message->messageId)]);
    Queue::assertPushed(RunAssistantTurn::class, 1);

    FakeModel::swap([Reply::withText('Předám to.')]);
    expect(Turns::run($a, $room))->toBeFalse()
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('úklid bez tahu zdravý běžící tah neukončí, jen pošle job, který ho převezme', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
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
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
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

it('předání vyjmenuje i volání poslední odpovědi, o kterých brána ještě nerozhodla', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Je volno ve čtvrtek?')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    app()->instance(ToolGate::class, new class implements ToolGate
    {
        public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
        {
            throw new RuntimeException('Worker spadl před rozhodnutím brány.');
        }

        public function refuse(ToolCall $call, string $reason): GateVerdict
        {
            throw new RuntimeException('Worker spadl před rozhodnutím brány.');
        }
    });
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    [$turn] = Turns::all($a);
    Queue::fake();

    app()->call([new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, $turn->id, 1), 'handle']);

    expect(Turns::steps($a))->toBe(['model_reply', 'proposal'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: true, pendingTools: [
            ['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'lookup'],
        ])]);
});

it('předání pod klíčem tahu vznikne jednou; další pokus s jiným důvodem ho vezme jako hotové', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, FALLBACK_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    $turn = app(TurnJournal::class)->running($a->id, 'room', $room);
    $handoff = app(TurnHandoff::class);

    $first = $handoff->ask($turn, FallbackReason::ToolLimit, false, []);
    $second = $handoff->ask($turn, FallbackReason::ResumeLimit, true, []);

    expect($second)->toBe($first)
        ->and(array_column(Turns::handoffs($a), 'payload'))->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['reason'])->toBe('tool_limit');
});

it('skončený tah databáze nedovolí změnit ani vrátit do běhu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    FakeModel::swap([Reply::withText('Předám to.')]);
    Turns::run($a, (string) Rooms::sms($a, FALLBACK_PHONE)->roomId);
    $update = fn (array $values) => CompanyContext::run($a->id, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->update($values), Connections::LOG);

    expect(fn () => $update(['state' => 'running']))->toThrow(QueryException::class, 'už skončil')
        ->and(fn () => $update(['last_input_id' => (string) Str::uuid7()]))->toThrow(QueryException::class, 'permission denied');
});
