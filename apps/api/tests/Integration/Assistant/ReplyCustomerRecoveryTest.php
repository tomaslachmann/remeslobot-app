<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Draft\ReplyDraft;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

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

it('obnovený tah po pádu před zápisem výsledku: zpráva je pod klíčem, kontrola se neopakuje, druhá zpráva nevznikne a model se nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toHaveCount(1);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toHaveCount(1)
        ->and($model->remaining())->toBe(1)
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result'])
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('tah, který spadl po zařazení odpovědi a skončí zálohou: šablona už nejde a řemeslník nemá co řešit', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = Turns::all($a)[0];
    app(AssistantTurns::class)->abandon($a->id, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $turn->id, 1, FallbackReason::RetriesExhausted);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(Turns::all($a)[0]->state)->toBe('failed');
});

it('poslední pojistka po odeslané odpovědi: tah skončí bez předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = Turns::all($a)[0];
    app(AssistantTurns::class)->lastResort($a->id, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $turn->id, 1, FallbackReason::RetriesExhausted);

    expect(Turns::handoffs($a))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::all($a)[0]->state)->toBe('failed');
});

it('tah, který po odeslané odpovědi přeběhl strop převzetí: předání nevznikne, zákazník má jednu zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = Turns::all($a)[0];
    DB::connection(Connections::OWNER)->table('assistant_turns')->where('id', $turn->id)->update(['attempts' => AssistantTurns::MAX_ATTEMPTS]);
    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and($model->remaining())->toBe(0);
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

it('tah, který po vyčerpaných pokusech spadl až po šabloně: zamítnutá odpověď při obnově neodejde, zákazník má jednu zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ReplyTurns::call('Dám vám 20 % slevu.'), ReplyTurns::checkFinds('20 % sleva'),
        ReplyTurns::call('Dám vám 10 % slevu.', [], 'call_second'), ReplyTurns::checkFinds('10 % sleva'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and($model->remaining())->toBe(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('odchozí zprávy odpověď odmítly a tah spadl dřív, než vzal zálohu: další pokus smí, zákazník má jednu zprávu', function () {
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'proposal');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);

    Turns::repairInserts();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $model->push(ReplyTurns::call('Kde se to bude dělat?', [], 'call_second'), ReplyTurns::checkPasses());
    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde se to bude dělat?'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('selhání kontrolního volání: nic neodejde, job to zkusí znovu a pak odpověď odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);

    $model->push(ReplyTurns::checkPasses());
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
    $model->push(ReplyTurns::checkPasses());
    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('druhé volání odpovědi z tahu, který ji už poslal: neodejde, kontrola se neplatí a tah končí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $turn = app(TurnJournal::class)->running($a->id, RoomTurnSubject::NAME, $room);
    $call = ReplyTurns::call('A ještě něco.', [], 'call_second')->toolCalls()[0];
    $outcome = app(ReplyCustomerTool::class)->run($call, new ToolRun($turn, TurnKey::call($turn->id, 99, 0), Actor::assistant($a->id)));

    expect($outcome->text)->toBe(ReplyCustomerTool::ALREADY_SENT)
        ->and($outcome->isError)->toBeTrue()
        ->and($outcome->endsTurn)->toBeTrue()
        ->and($outcome->reply)->toBeNull()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1);
});

it('obnova po vyčerpaných pokusech: pokusy došly, kontrola se neopakuje, model se nevolá a jede záloha', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ReplyTurns::call('Dám vám 20 % slevu.'), ReplyTurns::checkFinds('20 % sleva'),
        ReplyTurns::call('Dám vám 10 % slevu.', [], 'call_second'), ReplyTurns::checkFinds('10 % sleva'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::breakInserts('assistant_turn_steps', 'proposal');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(Turns::outbound($a, $room))->toBe([]);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and($model->remaining())->toBe(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

/*
 * Na `exhausted()` přesně na stropu běžný tah nedojde: třetí neúspěch tah končí, v režimu zákazníka
 * brána pustí jedno volání na odpověď (dvě odpovědi v jedné odmítne obě, `ReplyCustomerEndTest`)
 * a obnovený tah, který třetí volání přehrává, dostane stejný výsledek i z `replayed()`. Pojistku
 * proto drží přímé volání `ReplyDraft::compose()` nad doběhlým tahem.
 */
it('strop pokusů drží přesně: po dvou neúspěšných voláních jde další ke kontrole, po třech už ne', function (int $failed, bool $checked) {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    // Místo bez tvrzení je chyba kontraktu: pokus spotřebuje, kontrolu nevolá.
    $broken = fn (int $n) => ReplyTurns::call('Bude to {claim:1}.', [], "call_broken_{$n}");
    $model = FakeModel::swap([...array_map($broken, range(1, $failed)), ...($failed < ReplyCustomerTool::MAX_FAILED_CALLS ? [ReplyTurns::call('Kde to je?', [], 'call_sent'), ReplyTurns::checkPasses()] : [])]);
    Turns::run($a, $room);
    $before = count(ReplyTurns::checkCalls($model));
    $model->push(ReplyTurns::checkPasses());

    $turn = Turns::first($a);
    $call = ReplyTurns::call('A kdy se vám to hodí?', [], 'call_next')->toolCalls()[0];
    $draft = app(ReplyDraft::class)->compose($call, new ToolRun($turn, TurnKey::call($turn->id, 99, 0), Actor::assistant($a->id)), true);

    expect(count(ReplyTurns::checkCalls($model)) - $before)->toBe($checked ? 1 : 0);
    $checked
        ? expect($draft)->toBeArray()
        : expect($draft)->toBeInstanceOf(ToolOutcome::class)->and($draft->text)->toBe(ReplyCustomerTool::NO_ATTEMPTS)->and($draft->endsTurn)->toBeTrue();
})->with(['pod stropem' => [ReplyCustomerTool::MAX_FAILED_CALLS - 1, true], 'na stropu' => [ReplyCustomerTool::MAX_FAILED_CALLS, false]]);
