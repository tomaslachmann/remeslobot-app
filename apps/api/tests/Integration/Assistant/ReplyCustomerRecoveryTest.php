<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * `reply_customer` po pádu tahu (#623): obnovený tah se o zprávě rozhoduje podle zpráv pod klíči a
 * výsledků volání, kontrola se neplatí dvakrát a z jednoho tahu nejde víc než jedna zpráva.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

it('obnovený tah po pádu před zápisem výsledku: zpráva je pod klíčem, kontrola se neopakuje, druhá zpráva nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toHaveCount(1);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(ReplyCustomerTool::SENT)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('tah, který spadl po zařazení odpovědi a skončí zálohou: šablona už nejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = Turns::all($a)[0];
    app(AssistantTurns::class)->abandon($a->id, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $turn->id, 1, FallbackReason::RetriesExhausted);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?']);
});

it('obnovený tah po zamítnuté odpovědi: kontrola se neopakuje a zamítnutý text neodejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Dám vám 20 % slevu.'), ReplyTurns::checkFinds('20 % sleva'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    $model->push(ReplyTurns::checkPasses(), Reply::withText('Hotovo.'));
    Turns::run($a, $room);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('tah, který spadl až po šabloně zálohy stropu: zamítnutá odpověď při obnově neodejde, zákazník má jednu zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $note = fn (int $i) => Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => "Poznámka {$i}"], id: "call_note_{$i}");
    $model = FakeModel::swap([$note(1), $note(2), $note(3), $note(4), ReplyTurns::call('Dám vám 20 % slevu.'), ReplyTurns::checkFinds('20 % sleva')]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);

    Turns::repairInserts();
    $model->push(ReplyTurns::checkPasses());
    Turns::run($a, $room);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('selhání kontrolního volání: nic neodejde, job to zkusí znovu a pak odpověď odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);

    $model->push(ReplyTurns::checkPasses(), Reply::withText('Hotovo.'));
    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('useknutá odpověď kontroly je selhání, ne souhlas, i s úplným JSON: nic neodejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([ReplyTurns::call('Kde to je?'), new Reply([new Text('{"unsupported_claims":false,"found":[]}')], StopReason::MaxTokens)]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);
});

it('šablona zálohy z úklidu a pád před koncem tahu: převzatý tah odpověď nepošle, zákazník má jednu zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::breakTurnEnd();
    $turn = Turns::all($a)[0];
    expect(fn () => app(AssistantTurns::class)->abandon($a->id, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $turn->id, 1, FallbackReason::RetriesExhausted))->toThrow(QueryException::class);
    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);

    Turns::repairInserts();
    $model->push(ReplyTurns::checkPasses(), Reply::withText('Hotovo.'));
    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReplyCustomerTool::ALREADY_SENT)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('obnova po druhém volání, když odpověď už odešla: model nečte „neodešla“, ale že odešla', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), ReplyTurns::call('A ještě něco.', [], 'call_second'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    $model->push(Reply::withText('Hotovo.'));
    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[1][0])->toStartWith(ReplyCustomerTool::ALREADY_SENT)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?']);
});

it('obnova po vyčerpaných pokusech: model nečte „přepiš a zavolej znovu“, ale že pokusy došly', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ReplyTurns::call('Dám vám 20 % slevu.'), ReplyTurns::checkFinds('20 % sleva'),
        ReplyTurns::call('Dám vám 10 % slevu.', [], 'call_second'), ReplyTurns::checkFinds('10 % sleva'),
        ReplyTurns::call('Dám vám 5 % slevu.', [], 'call_third'),
        fn () => throw ModelFailed::because('Výpadek poskytovatele.'),
    ]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    $model->push(Reply::withText('Konec.'));
    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[2][0])->toStartWith(ReplyCustomerTool::NO_ATTEMPTS)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});
