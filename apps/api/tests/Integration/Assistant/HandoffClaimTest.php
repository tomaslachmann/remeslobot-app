<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Tvrzení `handoff` přes šev tahu s fake modelem (#629, AC2 #214). Zakladatel 3. 11. 2026:
 * „Slevy budou chtit vzdy potvrzeni uzivatele rekl bych“: sleva jde vždy řemeslníkovi, i s povolením
 * oblasti. Zákazník dostane šablonu předání, řemeslník jednu otázku s tématem a slevou.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

function handoffClaim(string $topic = 'discount', ?int $discount = 2000): array
{
    return ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => $discount];
}

/** Text, který model napsal zákazníkovi, ale k zákazníkovi nesmí. */
const HANDOFF_CLAIM_MODEL_TEXT = 'Slevu 20 % vám určitě dá.';

it('sleva jde řemeslníkovi i s povolením oblasti: zákazník jen šablonu, řemeslník jednu otázku s tématem a slevou', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true);
    $model = FakeModel::swap([ReplyTurns::call(HANDOFF_CLAIM_MODEL_TEXT, [handoffClaim()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];
    $handoff = Turns::handoff($turn, 'no_customer_reply', true);
    $handoff['payload'] = [...$handoff['payload'], 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null];

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([$handoff])
        ->and(Turns::steps($company))->toContain('gate_decision:execute')
        ->and(GrantedAreas::$asked)->not->toContain(HandoffClaim::class)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and($model->remaining())->toBe(1)
        ->and($turn->state)->toBe('done');
});

it('bez povolení je to totéž a téma bez částky dojde taky', function (string $topic) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim($topic, null)])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => $topic, 'requested_discount_bp' => null, 'quote_id' => null]);
})->with(HandoffContent::TOPICS);

it('předání má přednost: potvrzená cena vedle něj k zákazníkovi nejde a karta nevznikne', function (bool $priceFirst, bool $granted) {
    $company = Companies::create('Hájek podlahy');
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    $room = ReplyTurns::room($company);
    GrantedAreas::install($granted);
    $claims = $priceFirst ? [$price, handoffClaim()] : [handoffClaim(), $price];
    $model = FakeModel::swap([ReplyTurns::call('Vyjde to {claim:1} a {claim:2}.', $claims)]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::steps($company))->not->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->not->toContain(PriceClaim::class)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000])
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0);
})->with(['cena první' => true, 'cena druhá' => false])->with(['s povolením' => true, 'bez povolení' => false]);

it('nesmyslná sleva: tah skončí obyčejným předáním bez tématu a bez dalšího pokusu', function (mixed $discount) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount]]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', true)])
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and($model->remaining())->toBe(1);
})->with(['nula' => 0, 'záporná' => -100, 'přes sto procent' => 10001]);

it('v režimu „mluvím jen já“ dojde téma řemeslníkovi a zákazník dostane jen šablonu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call(HANDOFF_CLAIM_MODEL_TEXT, [handoffClaim()])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000]);
});

it('obnova tahu: druhá otázka ani druhá šablona nevznikne', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim()])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount'])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::all($company)[0]->state)->toBe('done')
        ->and($model->remaining())->toBe(0);
});

it('předání po ask_tradesman v témže tahu slevu neztratí a šablona je jedna', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask'),
        ReplyTurns::call('Zeptám se.', [handoffClaim()]),
    ]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['requested_discount_bp' => 2000])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('nástroj nabízí tvrzení handoff s tématem a slevou a řekne Báře, že to nechá na řemeslníkovi', function () {
    $definition = app(ReplyCustomerTool::class)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $handoff = array_values(array_filter($schema['properties']['claims']['items']['anyOf'], fn (array $kind) => $kind['properties']['kind']['enum'] === ['handoff']));

    expect($handoff)->toHaveCount(1)
        ->and($handoff[0]['required'])->toBe(['kind', 'topic_kind', 'requested_discount_bp'])
        ->and($handoff[0]['additionalProperties'])->toBeFalse()
        ->and($handoff[0]['properties']['topic_kind']['enum'])->toBe(HandoffContent::TOPICS)
        ->and($handoff[0]['properties']['requested_discount_bp']['type'])->toBe(['integer', 'null'])
        ->and($definition->description)->toContain('tvrzení handoff');
});

it('obsah předání drží téma a slevu ve tvaru', function (array $fields) {
    $payload = ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '0190a0a0-0000-7000-8000-000000000001', 'pending_tools' => [], 'customer_notified' => true];

    expect(fn () => (new HandoffContent)->validate([...$payload, ...$fields], 'invalid'))->toThrow(Rejection::class);
})->with([
    'neznámé téma' => [['topic_kind' => 'x']],
    'sleva nula' => [['requested_discount_bp' => 0]],
    'sleva přes sto procent' => [['requested_discount_bp' => 10001]],
    'sleva jako text' => [['requested_discount_bp' => '2000']],
    'nabídka mimo UUID' => [['quote_id' => 'x']],
]);
