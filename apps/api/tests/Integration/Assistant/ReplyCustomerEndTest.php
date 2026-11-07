<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Konec tahu kolem `reply_customer` (#626): odpovědí tah končí, co odejít nemůže, jde rovnou do
 * zálohy se správným důvodem a strop volání nechá odpovědi místo. Zákazník má jednu zprávu a
 * řemeslník otázku jen, když je potřeba.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Volání ostatního nástroje, každé ve vlastní odpovědi modelu.
 *
 * @return list<Reply>
 */
function otherCalls(int $count): array
{
    return array_map(fn (int $i) => Reply::withToolCall('lookup', [], id: "call_{$i}"), range(1, $count));
}

it('po odeslané odpovědi se model už nevolá: tah je hotový, jedna zpráva a žádné předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and($model->prompts())->toHaveCount(2)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('odpověď v jedné odpovědi modelu s dalším nástrojem: druhé volání brána odmítne a tah končí odpovědí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $both = new Reply([
        new ToolCall('call_reply', ReplyCustomerTool::NAME, '{"text":"Kde to je?","claims":[]}'),
        new ToolCall('call_lookup', 'lookup', '{}'),
    ], StopReason::ToolCall);
    $model = FakeModel::swap([$both, ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and(LookupTool::$runs)->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('odpověď na posledním volání stropu: tah je hotový bez předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(4), ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and($model->remaining())->toBe(1)
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('strop nechá místo na odpověď: po pěti voláních ostatních nástrojů odpověď ještě odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(5), ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[4][0])->toEndWith('V tomto tahu ti zbývá volání nástrojů: 0.')
        ->and(LookupTool::$runs)->toHaveCount(5)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('po stropu má odpověď i další pokus po nálezu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([
        ...otherCalls(5),
        ReplyTurns::call('Přijedeme zítra.'), ReplyTurns::checkFinds('Přijedeme zítra'),
        ReplyTurns::call('Kde to je?', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('neúspěšná odpověď z rozpočtu ostatních nástrojů neubírá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ...otherCalls(1),
        ReplyTurns::call('Přijedeme zítra.'), ReplyTurns::checkFinds('Přijedeme zítra'),
        Reply::withText('Předám to.'),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[1][0])->toEndWith('V tomto tahu ti zbývá volání nástrojů: 4.');
});

it('jiný nástroj po stropu: brána ho odmítne, model se už nevolá a tah končí zálohou stropu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(6), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);
    $turn = Turns::all($a)[0];

    expect($model->remaining())->toBe(1)
        ->and(LookupTool::$runs)->toHaveCount(5)
        ->and(Turns::steps($a))->toContain('gate_decision:reject')
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, FallbackReason::ToolLimit->value, true)])
        ->and($turn->state)->toBe('done');
});

it('po stropu bez odpovědi: zákazník dostane šablonu a řemeslník předání s důvodem, že odpověď nepadla', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([...otherCalls(5), Reply::withText('Předám to.')]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff(Turns::all($a)[0], FallbackReason::NoCustomerReply->value, true)]);
});

it('odchozí zprávy odpověď odmítnou: tah neskončí jako odeslaný, model se nevolá, zákazník dostane šablonu a řemeslník předání', function () {
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = CheckedReply::class;
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);
    $turn = Turns::all($a)[0];

    expect($model->remaining())->toBe(1)
        ->and(RecordingOutbound::$sent)->toHaveCount(2)
        ->and(RecordingOutbound::$sent[0]['message']->content)->toBeInstanceOf(CheckedReply::class)
        ->and(RecordingOutbound::$sent[1]['message']->content)->toBeInstanceOf(HandoffTemplate::class)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, FallbackReason::NoCustomerReply->value, true)])
        ->and($turn->state)->toBe('done');
});

it('otázka na řemeslníka a vyčerpané pokusy: předání nepřibude, zákazník dostane šablonu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Kolik to bude stát?'], id: 'call_ask'),
        ReplyTurns::call('Bude to pět tisíc.'), ReplyTurns::checkFinds('pět tisíc'),
        ReplyTurns::call('Bude to levné.', [], 'call_second'), ReplyTurns::checkFinds('levné'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toBe([]);
});
