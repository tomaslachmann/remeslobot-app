<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Hranice tahu (review #157): strop volání nástrojů i uvnitř jedné odpovědi modelu, vstupy nad
 * strop tahu se nepřeskočí, kurzor vstupů je pro každý režim zvlášť a zámek subjektu je vždy
 * v databázové cache.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

const LIMITS_PHONE = '+420777123456';

function lookupCalls(int $count): Reply
{
    return new Reply(array_map(fn (int $i) => new ToolCall("call_{$i}", 'lookup', '{}'), range(1, $count)), StopReason::ToolCall);
}

it('odpověď s víc voláními, než zbývá ze stropu, provede jen ty pod stropem; zbylé brána odmítne a tah skončí zálohou', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$limit = 2;
    $model = FakeModel::swap([lookupCalls(3), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect(LookupTool::$runs)->toHaveCount(2)
        ->and($model->remaining())->toBe(1)
        ->and(Turns::steps($a))->toBe([
            'model_reply',
            'gate_decision:execute', 'tool_result', 'gate_decision:execute', 'tool_result', 'gate_decision:reject', 'tool_result',
            'proposal',
        ])
        ->and($turn->state)->toBe('done')
        ->and(TradesmanTestMode::$fellBack)->toBe([$turn->id])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: false)]);
});

it('odpověď, která strop přesně vyčerpá, model už nevolá a tah skončí zálohou stropu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$limit = 2;
    $model = FakeModel::swap([lookupCalls(2), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect(LookupTool::$runs)->toHaveCount(2)
        ->and($model->remaining())->toBe(1)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: false)]);
});

it('v režimu bez paralelních volání brána odmítne každé další volání téže odpovědi; model dostane výsledek ke každému', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, LIMITS_PHONE, 'Je volno ve čtvrtek?')->roomId;
    $model = FakeModel::swap([lookupCalls(2), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(LookupTool::$runs)->toHaveCount(1)
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(3,
            new ToolResult('call_1', 'Stav: vše v pořádku.'),
            new ToolResult('call_2', ToolCalls::ONE_PER_REPLY, true),
        ))
        ->and(Turns::steps($a))->toBe([
            'model_reply', 'gate_decision:execute', 'tool_result', 'gate_decision:reject', 'tool_result', 'model_reply', 'model_failure', 'proposal',
        ]);
});

it('vstupy nad strop tahu se nepřeskočí: tah vezme nejstarší a zbytek další tah', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, LIMITS_PHONE, 'Zpráva 1')->roomId;
    foreach (range(2, 21) as $i) {
        Rooms::sms($a, LIMITS_PHONE, "Zpráva {$i}");
    }
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails(), Reply::withText('I tohle.'), ReplyTurns::forcedFails()]);

    expect(Turns::run($a, $room))->toBeTrue()
        ->and(Turns::run($a, $room))->toBeFalse();
    // Za každým tahem je jeho vynucená odpověď (#1070).
    [$first, , $second] = $model->prompts();

    expect(Turns::inputsOf($first))->toContain('"Zpráva 1"')->toContain('"Zpráva 20"')->not->toContain('"Zpráva 21"')
        ->and(Turns::inputsOf($second))->toContain('"Zpráva 21"')->not->toContain('"Zpráva 20"')
        ->and(Turns::all($a)[1]->after_input_id)->toBe(Turns::all($a)[0]->last_input_id);
});

it('kurzor nezodpovězených vstupů je pro každý režim zvlášť: novější vstup jiného režimu starší nepřeskočí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, LIMITS_PHONE, 'Kape mi baterie.')->roomId;
    $call = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), 'Vzkaz z hovoru.', senderAddress: LIMITS_PHONE));
    // Tah řemeslníka vynucenou odpověď nedostane, zákaznický ano (#1070).
    $model = FakeModel::swap([Reply::withText('Poznamenáno.'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    expect($call->roomId)->toBe($room);

    Turns::run($a, $room, AssistantMode::Tradesman);

    expect(Turns::run($a, $room))->toBeFalse()
        ->and(Turns::inputsOf($model->prompts()[1]))->toContain('Kape mi baterie.')->not->toContain('Vzkaz z hovoru.')
        ->and(array_column(Turns::all($a), 'mode'))->toBe(['tradesman', 'customer']);
});

it('zámek subjektu tahu je v databázové cache, i když výchozí cache je array: job pod cizím zámkem neběží', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, LIMITS_PHONE, 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    $lock = Cache::store('database')->lock((new SubjectLock($a->id, 'room', $room))->key(), 60);
    expect(config('cache.default'))->toBe('array')
        ->and(config('cache.lock_store'))->toBe('database')
        ->and($lock->get())->toBeTrue();

    try {
        dispatch(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer));
    } finally {
        $lock->release();
    }

    expect(Turns::all($a))->toBe([])
        ->and($model->prompts())->toBe([]);
});
