<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Úklid po jobu tahu (review #157): ukončí jen tah, který selhal, v tomtéž pokusu; vypršelý job
 * bez tahu zapíše vstupy jako skončený tah `not_started` s předáním; poslední pojistka běží
 * jen pod zámkem subjektu. Když předání trvale nejde založit, koloběh má strop: tah skončí
 * `handoff_failed` se stopou a logem a místnost se neucpe.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

afterEach(fn () => Turns::repairInserts());

const RECOVERY_PHONE = '+420777123456';

const RECOVERY_HANDOFF = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.';

it('úklid ukončí jen tah, který selhal, a jen v tomtéž pokusu; pak pošle job na zprávy, které mezitím přišly', function () {
    $a = Companies::create('Hájek instalatérství');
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

it('job vyprší ve frontě poprvé: bez předání zkusí jednou nový tah a ten odpoví normálně', function () {
    $a = Companies::create('Hájek instalatérství');
    $call = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), 'Vzkaz: ozvěte se.', senderAddress: RECOVERY_PHONE));
    $room = (string) $call->roomId;
    Queue::fake();

    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Tradesman))->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));
    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $job) => $job->turnId === null && $job->round === 0);
    app()->call([new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Tradesman), 'handle']);

    expect(Turns::all($a))->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->round === 1 && $job->delay === 0 && $job->untilInputId === $call->messageId);

    $model = FakeModel::swap([Reply::withText('Ozvu se mu.'), ReplyTurns::forcedFails()]);
    expect(Turns::run($a, $room, AssistantMode::Tradesman))->toBeFalse()
        ->and(Turns::all($a)[0])->state->toBe('done')->error->toBeNull()
        ->and($model->prompts())->toHaveCount(1)
        ->and(Turns::handoffs($a))->toBe([]);
});

it('job vyprší podruhé pro tytéž vstupy: vstupy dostane řemeslník jako skončený tah not_started a žádný jiný tah je nezpracuje znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $first = Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.');
    $room = (string) $first->roomId;
    Queue::fake();
    $recover = fn (int $round, ?string $until = null) => app()->call([new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, round: $round, untilInputId: $until), 'handle']);

    // Druhé vypršení: job kola 1 (pokus o nový tah) spadl a jeho úklid nese kolo i hranici vstupů dál.
    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, round: 1, untilInputId: $first->messageId))->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));
    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $job) => $job->round === 1 && $job->untilInputId === $first->messageId);
    $recover(1, $first->messageId);
    $recover(1, $first->messageId);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('not_started')->model->toBeNull()
        ->after_input_id->toBeNull()->last_input_id->toBe($first->messageId)
        ->and(Turns::all($a))->toHaveCount(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'not_started', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toBe([['channel' => 'sms', 'body' => RECOVERY_HANDOFF]]);
    Queue::assertNotPushed(RunAssistantTurn::class);

    // Fronta je pořád pozadu a přišel další vstup: po dvou vypršeních nese druhé předání jen ten nový (PROBE 5+6).
    $second = Rooms::sms($a, RECOVERY_PHONE, 'Haló?');
    $recover(0);
    expect(Turns::all($a))->toHaveCount(1);
    $recover(1, $second->messageId);
    [, $next] = Turns::all($a);

    expect($next)->error->toBe('not_started')->after_input_id->toBe($first->messageId)->last_input_id->toBe($second->messageId)
        ->and(array_column(array_column(Turns::handoffs($a), 'payload'), 'last_input_id'))->toBe([$first->messageId, $second->messageId]);

    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    expect(Turns::run($a, $room))->toBeFalse()
        ->and(Turns::all($a))->toHaveCount(2);
});

it('úklid kola ≥ 1 předá jen vstupy, které čekaly při prvním vypršení; novější zpráva projde normálním tahem (PROBE 11)', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = fn (string $text) => Rooms::receive($a, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), $text, senderAddress: RECOVERY_PHONE));
    $first = $message('Vzkaz: ozvěte se.');
    $room = (string) $first->roomId;

    // Job kola 1 čekal na zámek za dlouhým tahem, který vstup z prvního vypršení mezitím zodpověděl.
    FakeModel::swap([Reply::withText('Ozvu se mu.'), ReplyTurns::forcedFails()]);
    expect(Turns::run($a, $room, AssistantMode::Tradesman))->toBeFalse();
    $second = $message('Vzkaz: a ještě kohoutek.');
    Queue::fake();
    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Tradesman, round: 1, untilInputId: $first->messageId))->failed(new MaxAttemptsExceededException('Job vypršel ve frontě.'));
    app()->call([Queue::pushed(RecoverAssistantTurn::class)->first(), 'handle']);

    expect(array_column(Turns::all($a), 'state'))->toBe(['done'])
        ->and(Turns::handoffs($a))->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->round === 0 && $job->untilInputId === null);

    $model = FakeModel::swap([Reply::withText('Kohoutek mu připomenu.'), ReplyTurns::forcedFails()]);
    expect(Turns::run($a, $room, AssistantMode::Tradesman))->toBeFalse();
    [, $next] = Turns::all($a);

    expect($next)->state->toBe('done')->error->toBeNull()->last_input_id->toBe($second->messageId)
        ->and($model->prompts())->toHaveCount(1)
        ->and(Turns::handoffs($a))->toBe([]);
});

it('úklid bez tahu zdravý běžící tah neukončí, jen pošle job, který ho převezme', function () {
    $a = Companies::create('Hájek instalatérství');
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
    $a = Companies::create('Hájek instalatérství');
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
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails(), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::breakInserts('proposals');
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
        // Na další tah zbývá jeho odpověď i vynucená odpověď (#1070): obnova po selhaném vynucení model nevolá.
        ->and($model->remaining())->toBe(2)
        ->and(Turns::handoffs($a))->toBe([]);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['company_id'] === $a->id && $context['turn_id'] === $turn->id);

    Turns::repairInserts();
    $next = Rooms::sms($a, RECOVERY_PHONE, 'Haló?');
    expect(Turns::run($a, $room))->toBeFalse();
    [, $second] = Turns::all($a);

    expect($second)->state->toBe('done')->after_input_id->toBe($turn->last_input_id)->last_input_id->toBe($next->messageId);
});

it('na stropu tah, jehož předání vzniklo a spadla až šablona, končí důvodem zálohy, ne handoff_failed', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    app()->instance(OutboundMessages::class, new class implements OutboundMessages
    {
        public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
        {
            throw new RuntimeException('Odchozí zprávy spadly.');
        }

        public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey): ?Result
        {
            return null;
        }
    });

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
        ->and($turn)->state->toBe('failed')->error->toBe('resume_limit')
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('poslední pojistka bez předání tah nechá běžet a pošle job dalšího kola se zpožděním', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withToolCall('lookup', [], id: 'call_lookup')]);
    LookupTool::$crashes = 1;
    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    [$turn] = Turns::all($a);
    Turns::breakInserts('proposals');
    Queue::fake();
    Log::spy();

    (new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, $turn->id, 1, round: 2))->failed(new RuntimeException('Úklid selhal.'));

    expect(Turns::all($a)[0]->state)->toBe('running');
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->round === 3 && $job->delay === RecoverAssistantTurn::delayAfter(3));
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['company_id'] === $a->id && ($context['turn_id'] ?? null) === $turn->id);
});

it('úklid bez tahu, který selže, nechá stopu i pokračování: critical s firmou a job dalšího kola se zpožděním (PROBE 8)', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.');
    $room = (string) $message->roomId;
    Turns::breakInserts('proposals');
    Queue::fake();
    Log::spy();
    // Druhé vypršení (kolo 1): úklid zkusí předání not_started a to spadne.
    $recover = new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, round: 1, untilInputId: $message->messageId);

    expect(fn () => app()->call([$recover, 'handle']))->toThrow(RuntimeException::class);
    $recover->failed(new RuntimeException('Předání nejde založit.'));

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->round === 2 && $job->delay === RecoverAssistantTurn::delayAfter(2));
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['company_id'] === $a->id && $context['subject_id'] === $room);

    // Předání je informace, ne podmínka odpovědi: další job vstup zpracuje běžným tahem.
    Turns::repairInserts();
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    expect(Turns::run($a, $room))->toBeFalse()
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('trvalá chyba před založením tahu: řetěz Run → Recover má konečně kol, rostoucí zpoždění a stopu (PROBE 9)', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = Rooms::sms($a, RECOVERY_PHONE, 'Kape mi baterie.');
    $room = (string) $message->roomId;
    Turns::breakInserts('assistant_turns');
    Log::spy();
    $round = 0;
    $until = null;
    $delays = [];

    while (count($delays) < 20) {
        Queue::fake();
        $recover = new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Customer, round: $round, untilInputId: $until);

        try {
            app()->call([$recover, 'handle']);
        } catch (Throwable $e) {
            $recover->failed($e);
        }
        $next = Queue::pushed(RunAssistantTurn::class)->first();

        if ($next === null) {
            break;
        }
        $delays[] = $next->delay;
        $round = $next->round;
        $until = $next->untilInputId;
    }

    expect($delays)->toBe([0, ...array_map(RecoverAssistantTurn::delayAfter(...), range(2, RecoverAssistantTurn::ROUNDS - 1))])
        ->and(Turns::all($a))->toBe([]);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $text, array $context) => str_contains($text, 'strop kol')
        && $context['company_id'] === $a->id && $context['subject_id'] === $room && $context['last_input_id'] === $message->messageId);
});
