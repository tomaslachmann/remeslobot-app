<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
 * v databázové cache. Pojistka kol jádra (#1274, {@see TurnRounds}) platí v každém režimu, i když
 * strop volání režimu stojí výš, i před odpovědí vrácenou s výtkou a i po pádu tahu.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

const LIMITS_PHONE = '+420777123456';

function lookupCalls(int $count): Reply
{
    return new Reply(array_map(fn (int $i) => new ToolCall("call_{$i}", 'lookup', '{}'), range(1, $count)), StopReason::ToolCall);
}

/** Kolo s jedním zápisem; každé jiným textem, aby to nebylo opakované volání (#1275). */
function roundNote(int $round): Reply
{
    return new Reply([new ToolCall("call_note_{$round}", 'write_note', json_encode(['text' => "Poznámka {$round}"], JSON_THROW_ON_ERROR))], StopReason::ToolCall);
}

/** @return list<Reply> kola `$from` až `$to`, každé s jedním zápisem */
function roundNotes(int $from, int $to): array
{
    return array_map(roundNote(...), range($from, $to));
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
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(Turns::customerLimit() - 2,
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
    $model = FakeModel::swap([Reply::withText('Předám to.')]);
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

it('pojistka kol: po 25 kolech se model už nevolá a tah skončí jako na stropu, i když strop volání režimu stojí výš', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$limit = 100;
    $model = FakeModel::swap([...roundNotes(1, TurnRounds::LIMIT + 5), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($model->remaining())->toBe(6)
        ->and(Turns::notesWritten($a))->toBe(TurnRounds::LIMIT)
        ->and($turn->state)->toBe('done')
        ->and(TradesmanTestMode::$fellBack)->toBe([$turn->id])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: false)]);
});

it('pojistka kol platí i před odpovědí vrácenou s výtkou: na posledním kole se výtka nepošle a tah skončí jako na stropu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$limit = 100;
    TradesmanTestMode::$rebukes = ['Přepiš to.'];
    $model = FakeModel::swap([...roundNotes(1, TurnRounds::LIMIT - 1), Reply::withText('Hotovo.'), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($model->remaining())->toBe(1)
        ->and(array_map(fn ($end) => $end->reply?->text(), TradesmanTestMode::$ended))->toBe(['Hotovo.'])
        ->and(TradesmanTestMode::$fellBack)->toBe([$turn->id])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: false)]);
});

it('zrušený tah na pojistce kol nic nezapíše: režim se o konci nedozví a předání nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$limit = 100;
    $model = FakeModel::swap([...roundNotes(1, TurnRounds::LIMIT + 5)]);
    $results = 0;
    // Zrušení přijde s výsledkem nástroje posledního kola: až po kontrole na začátku kola, před pojistkou.
    Event::listen(ToolResult::class, function (ToolResult $result, string $turnId) use (&$results): void {
        if (++$results === TurnRounds::LIMIT) {
            DB::connection(Connections::OWNER)->table('assistant_turns')->where('id', $turnId)->update(['cancelled_at' => now()]);
        }
    });

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($results)->toBe(TurnRounds::LIMIT)
        ->and($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($turn->state)->toBe('cancelled')
        ->and(TradesmanTestMode::$atLimit)->toBe([])
        ->and(TradesmanTestMode::$fellBack)->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('obnovený tah počítá kola dál: po pádu uprostřed nástrojů pojistka nezačne od nuly', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$limit = 100;
    // Ve 20. kole spadne worker uprostřed nástroje.
    $crash = function () {
        LookupTool::$crashes = 1;

        return lookupCalls(1);
    };
    $model = FakeModel::swap([...roundNotes(1, 19), $crash, ...roundNotes(21, TurnRounds::LIMIT + 5)]);

    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(RuntimeException::class, 'uprostřed nástrojů');
    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($model->remaining())->toBe(5)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: false)]);
});
