<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Tvrzení `handoff` přes šev tahu s fake modelem (#629, AC2 #214). Zakladatel 3. 11. 2026:
 * „Slevy budou chtit vzdy potvrzeni uzivatele rekl bych“: sleva jde vždy řemeslníkovi, i s povolením
 * oblasti. Zákazník dostane šablonu předání, řemeslník jednu otázku s tématem a slevou. Vedle odpovědi, která by šla
 * na kartu, jen otázka (zakladatel 13. 12. 2026: „Jedna karta na zprávu (Doporučeno)“, #1990).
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

/** @return array{Company, string} firma a místnost se zákazníkem */
function handoffClaimRoom(): array
{
    $company = Companies::create('Hájek podlahy');

    return [$company, ReplyTurns::room($company)];
}

/** Předání slevy 2000 z dřívějšího tahu čeká a zákazník napíše znovu. */
function handoffClaimWaiting(Company $company, string $room, string $message): void
{
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim()])]);
    Turns::run($company, $room);
    Rooms::sms($company, '+420777123456', $message);
}

function handoffClaim(string $topic = 'discount', ?int $discount = 2000): array
{
    return ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => $discount, 'quote_id' => null];
}

/** @return list<string> texty zpráv řemeslníkovi (oznámení) */
function handoffClaimNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()
        ->map(fn (object $p) => (string) (json_decode($p->payload, true)['text'] ?? ''))->all());
}

/** Věta o slevě, kterou kód doplní do odpovědi vedle jiných tvrzení. */
const HANDOFF_CLAIM_DISCOUNT_PHRASE = 'na slevu se zeptám řemeslníka';

/** Text, který model napsal zákazníkovi, ale k zákazníkovi nesmí. */
const HANDOFF_CLAIM_MODEL_TEXT = 'Slevu 20 % vám určitě dá.';

it('sleva jde řemeslníkovi i s povolením oblasti: zákazník jen šablonu, řemeslník jednu otázku s tématem a slevou', function () {
    [$company, $room] = handoffClaimRoom();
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
    [$company, $room] = handoffClaimRoom();
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim($topic, null)])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => $topic, 'requested_discount_bp' => null, 'quote_id' => null]);
})->with(HandoffContent::TOPICS);

// Zakladatel 13. 12. 2026: „Jedna karta na zprávu (Doporučeno)“, ruší „Cena na kartu, sleva otázkou“ (#1990).
it('jedna karta na zprávu: bez povolení cena a sleva, karta s odpovědí nevznikne, řemeslník jen otázku, zákazník šablonu předání', function (bool $priceFirst) {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install(false);
    [$claims, $text] = $priceFirst ? [[$price, handoffClaim()], 'Vyjde to orientačně {claim:1}, {claim:2}.'] : [[handoffClaim(), $price], 'Vyjde to orientačně {claim:2}, {claim:1}.'];
    $model = FakeModel::swap([ReplyTurns::call($text, $claims), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->toContain(PriceClaim::class)->not->toContain(HandoffClaim::class)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'customer_notified' => true])
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and($model->remaining())->toBe(1);
})->with(['cena první' => true, 'cena druhá' => false]);

// V režimu „mluvím jen já“ jde na kartu každá odpověď (#1071): ani tam vedle předání karta s odpovědí nevznikne (#1990).
it('„mluvím jen já“: cena a sleva, karta s odpovědí nevznikne, řemeslník jen otázku, zákazník šablonu předání', function () {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    Outbound::silent($company, CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    $model = FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, handoffClaim()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000])
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
});

it('věta pro zákazníka podle tématu nic nepřiznává ani neslibuje', function (string $topic, string $phrase) {
    expect(app(HandoffClaim::class)->phrase(handoffClaim($topic, null), new ScriptContent([], [], [], [], [])))->toBe($phrase);
})->with([
    'sleva' => ['discount', HANDOFF_CLAIM_DISCOUNT_PHRASE],
    'reklamace bez přiznání viny (#64)' => ['complaint', 'reklamaci předám řemeslníkovi'],
    'termín práce' => ['work_date', 'na termín práce se zeptám řemeslníka'],
    'cokoli jiného' => ['other', 'na to se zeptám řemeslníka'],
]);

it('bez šablony předání ve scénáři tvrzení oporu nemá (scénář tahu ji má vždy, šev ten stav nevyrobí)', function () {
    expect(app(HandoffClaim::class)->support(handoffClaim(), new ScriptContent([], [], [], [], [])))->toBeNull();
});

it('první pokus s předáním neprošel a druhý předání nemá: otázka nevznikne', function () {
    [$company, $room] = handoffClaimRoom();
    FakeModel::swap([
        ReplyTurns::call('Kde se bude pracovat?', [['kind' => 'info', 'topic_id' => 'company_profile'], handoffClaim()]),
        ReplyTurns::call('Kde se bude pracovat?', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Kde se bude pracovat?']);
});

it('tah bez odpovědi vedle čekajícího předání: jedna karta s tématem, žádná zpráva', function () {
    [$company, $room] = handoffClaimRoom();
    handoffClaimWaiting($company, $room, 'A kolik to bude?');
    BlindFake::knows($item = PriceList::item($company), 'test chyby: nepotvrzená položka ceníku v promptu není; fake ji posílá schválně, cena mimo scénář má skončit předáním');
    FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12], handoffClaim()])]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(2)
        ->and(Turns::handoffs($company)[1]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'customer_notified' => true])
        ->and(handoffClaimNotices($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('s povolením odejde cena s větou o slevě a sleva jde stejně řemeslníkovi', function () {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, handoffClaim()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $sent = 'Vyjde to orientačně 4–5 tisíc, '.HANDOFF_CLAIM_DISCOUNT_PHRASE.'.';

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([$sent])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['requested_discount_bp' => 2000, 'customer_notified' => false])
        ->and(handoffClaimNotices($company))->toBe(["Zákazníkovi jsem rovnou odpověděla: „{$sent}“"])
        ->and(Turns::all($company)[0]->state)->toBe('done');
});

it('odpověď bez peněz odejde sama s větou o slevě, kontrola dostane předání jako otázku řemeslníkovi', function () {
    [$company, $room] = handoffClaimRoom();
    GrantedAreas::install(false);
    $model = FakeModel::swap([ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', [['kind' => 'info', 'topic_id' => 'company_profile'], handoffClaim()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Kde se bude pracovat? A '.HANDOFF_CLAIM_DISCOUNT_PHRASE.'.'])
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[1])->toMatchArray(['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => ['topic_kind' => 'discount'], 'phrase' => HANDOFF_CLAIM_DISCOUNT_PHRASE])
        ->and(Turns::handoffs($company))->toHaveCount(1);
});

it('dokud odpověď neprojde, otázka nevznikne, a věta o slevě v textu chybět nesmí', function () {
    [$company, $room] = handoffClaimRoom();
    $claims = [['kind' => 'info', 'topic_id' => 'company_profile'], handoffClaim()];
    $model = FakeModel::swap([
        ReplyTurns::call('Kde se bude pracovat?', $claims),
        ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', $claims, 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain('Tvrzení 2 není v textu použité')
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Kde se bude pracovat? A '.HANDOFF_CLAIM_DISCOUNT_PHRASE.'.']);
});

it('cena mimo scénář vedle slevy: zákazník šablonu předání a sleva se neztratí', function () {
    [$company, $room] = handoffClaimRoom();
    BlindFake::knows($item = PriceList::item($company), 'test chyby: nepotvrzená položka ceníku v promptu není; fake ji posílá schválně, cena mimo scénář má skončit předáním');
    $model = FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12], handoffClaim()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'customer_notified' => true])
        ->and($model->remaining())->toBe(1);
});

it('vedle odpovědi se čekající téma neopakuje: druhá karta nevznikne a řemeslník dostane zprávu', function () {
    [$company, $room] = handoffClaimRoom();
    handoffClaimWaiting($company, $room, 'A co potřebujete vědět?');
    FakeModel::swap([ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', [['kind' => 'info', 'topic_id' => 'company_profile'], handoffClaim()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(handoffClaimNotices($company))->toBe([TurnQuestion::CUSTOMER_BACK])
        ->and(array_count_values(Turns::steps($company))['proposal'])->toBe(2)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT, 'Kde se bude pracovat? A '.HANDOFF_CLAIM_DISCOUNT_PHRASE.'.']);
});

it('obnova tahu s odpovědí vedle předání: druhá otázka nevznikne', function () {
    [$company, $room] = handoffClaimRoom();
    $model = FakeModel::swap([ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', [['kind' => 'info', 'topic_id' => 'company_profile'], handoffClaim()]), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toHaveCount(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(handoffClaimNotices($company))->toBe([]);
});

it('sleva mimo rozsah se bere jako neřečená částka a téma zůstane', function (int $discount) {
    [$company, $room] = handoffClaimRoom();
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount, 'quote_id' => null]]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => null])
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and($model->remaining())->toBe(1);
})->with(['nula' => 0, 'záporná' => -100, 'přes sto procent' => 10001]);

it('v režimu „mluvím jen já“ dojde téma řemeslníkovi a zákazník dostane jen šablonu', function () {
    [$company, $room] = handoffClaimRoom();
    Outbound::silent($company, CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call(HANDOFF_CLAIM_MODEL_TEXT, [handoffClaim()])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000]);
});

it('obnova tahu: druhá otázka ani druhá šablona nevznikne', function () {
    [$company, $room] = handoffClaimRoom();
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim()])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount'])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::all($company)[0]->state)->toBe('done')
        ->and(handoffClaimNotices($company))->toBe([])
        ->and($model->remaining())->toBe(0);
});

it('dvě předání v jedné odpovědi: model je opraví na jedno a sleva se neztratí', function () {
    [$company, $room] = handoffClaimRoom();
    $model = FakeModel::swap([
        ReplyTurns::call('Zeptám se.', [handoffClaim('work_date', null), handoffClaim()]),
        ReplyTurns::call('Zeptám se.', [handoffClaim()], 'call_second'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReplyCustomerTool::ONE_HANDOFF)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('dvě předání i napodruhé a napotřetí: tah skončí obyčejným předáním, zákazník jen šablonu', function () {
    [$company, $room] = handoffClaimRoom();
    $twice = [handoffClaim('work_date', null), handoffClaim()];
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', $twice), ReplyTurns::call('Zeptám se.', $twice, 'call_second'), ReplyTurns::call('Zeptám se.', $twice, 'call_third'), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect($model->remaining())->toBe(1)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->not->toHaveKey('topic_kind')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('zákazník se zeptá znovu na totéž: nová karta nevznikne, řemeslník dostane zprávu, druhou šablonu předání zákazník nedostane (#1182)', function (?int $discount) {
    [$company, $room] = handoffClaimRoom();
    handoffClaimWaiting($company, $room, 'Tak jak to vypadá s tou slevou?');
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim('discount', $discount)])]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['requested_discount_bp' => 2000])
        ->and(handoffClaimNotices($company))->toBe([TurnQuestion::CUSTOMER_BACK])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(array_column(Turns::all($company), 'state'))->toBe(['done', 'done'])
        ->and($model->remaining())->toBe(0);
})->with(['stejná částka' => 2000, 'bez částky' => null]);

it('čeká karta na 20 % a zákazník napíše 30 %: řemeslník dostane novou kartu s novou částkou', function () {
    [$company, $room] = handoffClaimRoom();
    handoffClaimWaiting($company, $room, 'Tak aspoň 30 %.');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim('discount', 3000)])]);

    Turns::run($company, $room);

    expect(array_map(fn (array $handoff) => $handoff['payload']['requested_discount_bp'], Turns::handoffs($company)))->toBe([2000, 3000])
        ->and(handoffClaimNotices($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('čeká karta na slevu a zákazník řekne jinou v korunách (#2444): každá výše je nová karta', function () {
    [$company, $room] = handoffClaimRoom();
    handoffClaimWaiting($company, $room, 'Tak aspoň pětistovku dolů.');
    foreach ([500, 700, 700] as $amount) {
        FakeModel::swap([ReplyTurns::call('Zeptám se.', [[...handoffClaim('discount', null), 'requested_discount_amount' => $amount]])]);
        Turns::run($company, $room);
        Rooms::sms($company, '+420777123456', 'Tak aspoň sedm stovek.');
    }

    expect(array_map(fn (array $handoff) => $handoff['payload']['requested_discount_amount'] ?? null, Turns::handoffs($company)))->toBe([null, 50000, 70000]);
});

it('vedle odpovědi s cenou se změněná částka taky dostane k řemeslníkovi', function () {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install(false);
    handoffClaimWaiting($company, $room, 'Tak aspoň 30 %, kolik to teda bude?');
    FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, handoffClaim('discount', 3000)]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(array_map(fn (array $handoff) => $handoff['payload']['requested_discount_bp'], Turns::handoffs($company)))->toBe([2000, 3000]);
});

it('čekající předání a cena, která by šla na kartu: řemeslník dostane zprávu, karta s cenou nevznikne (jedna karta na zprávu)', function () {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install(false);
    handoffClaimWaiting($company, $room, 'A kolik to bude?');
    FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, handoffClaim()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(handoffClaimNotices($company))->toBe([TurnQuestion::CUSTOMER_BACK])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0);
});

it('odeslaná cena vedle čekajícího předání: řemeslník dostane obě zprávy, klíče se nepotkají', function () {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    handoffClaimWaiting($company, $room, 'A kolik to bude?');
    FakeModel::swap([ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, handoffClaim()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $sent = 'Vyjde to orientačně 4–5 tisíc, '.HANDOFF_CLAIM_DISCOUNT_PHRASE.'.';

    expect(handoffClaimNotices($company))->toEqualCanonicalizing([TurnQuestion::CUSTOMER_BACK, "Zákazníkovi jsem rovnou odpověděla: „{$sent}“"]);
});

it('dvě předání na cestě přes kartu: model je opraví na jedno, karta s odpovědí nevznikne a sleva dojde otázkou', function () {
    [$company, $room] = handoffClaimRoom();
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2} a {claim:3}.', [$price, handoffClaim('work_date', null), handoffClaim()]),
        ReplyTurns::call('Vyjde to orientačně {claim:1}, {claim:2}.', [$price, handoffClaim()], 'call_second'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReplyCustomerTool::ONE_HANDOFF)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('jiné téma v téže místnosti dostane vlastní kartu', function () {
    [$company, $room] = handoffClaimRoom();
    handoffClaimWaiting($company, $room, 'A ještě ta prasklá dlažba.');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim('complaint', null)])]);

    Turns::run($company, $room);

    expect(array_map(fn (array $handoff) => $handoff['payload']['topic_kind'], Turns::handoffs($company)))->toBe(['discount', 'complaint'])
        ->and(handoffClaimNotices($company))->toBe([]);
});

it('výpis návrhů dá aplikaci téma a slevu předání a sedí na kontrakt', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [handoffClaim()])]);
    Turns::run($company, $room);

    $list = $this->withToken($token)->getJson("/api/companies/{$company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    expect($list->json('proposals.0.payload'))->toMatchArray(['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]);
});

it('předání po ask_tradesman v témže tahu slevu neztratí a šablona je jedna', function () {
    [$company, $room] = handoffClaimRoom();
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask'),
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
        ->and($handoff[0]['required'])->toBe(['kind', 'topic_kind', 'requested_discount_bp', 'requested_discount_amount', 'quote_id'])
        ->and($handoff[0]['additionalProperties'])->toBeFalse()
        ->and($handoff[0]['properties']['topic_kind']['enum'])->toBe(HandoffContent::TOPICS)
        ->and($handoff[0]['properties']['requested_discount_bp']['type'])->toBe('integer')
        ->and($handoff[0]['properties']['requested_discount_amount']['type'])->toBe('number')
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
    'nula korun' => [['requested_discount_amount' => 0]],
    'procenta i koruny' => [['requested_discount_bp' => 1000, 'requested_discount_amount' => 50000]],
    'nabídka mimo UUID' => [['quote_id' => 'x']],
]);
