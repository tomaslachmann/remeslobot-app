<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Risk\GrantedAreas;

/*
 * Sleva a reklamace mimo scénář (#64, návrh §2.2) přes šev tahu s fake modelem. Volby s dopadem na částku skládá
 * kód z `quote_id` a `requested_discount_bp` přes výpočet součtů dokladu; reklamace jde zákazníkovi jen šablonou.
 * Nabídka z `Quotes::content()` je na 7 000 Kč.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Europe/Prague'));
    // Konzumenti začínají od chvíle, kdy poprvé běží: tady si založí kurzor.
    app(EventConsumers::class)->run();
});

afterEach(fn () => Turns::repairInserts());

/** Odeslaná nabídka zákazníka místnosti `$room`. */
function discountOptionsQuote(Company $company, string $room, ?QuoteContent $content = null): string
{
    $person = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $id = CompanyActions::run($company, new CreateQuote(Jobs::create($company, $person), $content ?? Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, new SendQuote($id, 1))->ok())->toBeTrue();

    return $id;
}

/** Karta předání v místnosti, jak ji dá výpis aplikaci; `answer_options` jsou jen texty možností. */
function discountOptionsListed(mixed $test, ?int $discount, ?Closure $content = null, bool $withQuote = true): array
{
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    $room = ReplyTurns::room($company);
    $quote = $withQuote ? discountOptionsQuote($company, $room, $content?->__invoke()) : null;
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount, 'quote_id' => $quote]])]);
    Turns::run($company, $room);

    $list = $test->withToken($token)->getJson("/api/companies/{$company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    $card = $list->json('proposals.0');

    return [$company, $room, [...$card, 'answer_options' => array_column($card['answer_options'], 'option')]];
}

it('zákazník chce 10 %: řemeslník vidí částky po slevě 10 % a 5 % a volbu bez slevy', function () {
    [, , $card] = discountOptionsListed($this, 1000);

    expect($card['answer_options'])->toBe(['Po slevě 10 %: 6 300 Kč', 'Po slevě 5 %: 6 650 Kč', 'Bez slevy: 7 000 Kč'])
        ->and($card['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 1000]);
});

it('volby jsou sleva, kterou zákazník chce, polovina z ní a bez slevy; neřekl-li částku, 10 % a 5 %', function (?int $discount, array $options) {
    [, , $card] = discountOptionsListed($this, $discount);

    expect($card['answer_options'])->toBe($options);
})->with([
    'chce 20 %' => [2000, ['Po slevě 20 %: 5 600 Kč', 'Po slevě 10 %: 6 300 Kč', 'Bez slevy: 7 000 Kč']],
    'chce 12,5 %' => [1250, ['Po slevě 12,5 %: 6 125 Kč', 'Po slevě 6,25 %: 6 562,50 Kč', 'Bez slevy: 7 000 Kč']],
    'částku neřekl' => [null, ['Po slevě 10 %: 6 300 Kč', 'Po slevě 5 %: 6 650 Kč', 'Bez slevy: 7 000 Kč']],
    'polovina z nejmenší slevy je nula' => [1, ['Po slevě 0,01 %: 6 999,30 Kč', 'Bez slevy: 7 000 Kč']],
]);

it('částky počítá výpočet dokladu: hotovost se zaokrouhlí na koruny, bezhotovostně zůstanou haléře', function (PaymentMethod $payment, array $options) {
    $content = fn () => new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35050, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05', $payment);
    [, , $card] = discountOptionsListed($this, 500, $content);

    expect($card['answer_options'])->toBe($options);
})->with([
    'hotově' => [PaymentMethod::Cash, ['Po slevě 5 %: 6 660 Kč', 'Po slevě 2,5 %: 6 835 Kč', 'Bez slevy: 7 010 Kč']],
    'převodem' => [PaymentMethod::Cashless, ['Po slevě 5 %: 6 659,50 Kč', 'Po slevě 2,5 %: 6 834,75 Kč', 'Bez slevy: 7 010 Kč']],
]);

it('sleva bez nabídky volby nemá: řemeslník odpoví vlastními slovy', function () {
    [, , $card] = discountOptionsListed($this, 1000, withQuote: false);

    expect($card['answer_options'])->toBe([])
        ->and($card['payload'])->not->toHaveKey('discount_options');
});

it('ťuknutí na volbu Bára předá zákazníkovi: vstupem navazujícího tahu jsou slova volby', function () {
    [$company, , $card] = discountOptionsListed($this, 1000);

    Proposals::answer($company, Proposals::tradesman($company), $card['id'], ['option' => 'Po slevě 5 %: 6 650 Kč']);
    Turns::drainEvents();
    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek vám dá slevu 5 %.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);

    expect(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0])->toMatchArray(['body' => 'Po slevě 5 %: 6 650 Kč', 'from' => 'tradesman_answer'])
        ->and(FollowUpTurns::cards($company))->toHaveCount(1);
});

it('vlastní slova u předání zůstávají na rozhovoru s řemeslníkem: navazující tah nevznikne', function () {
    [$company, , $card] = discountOptionsListed($this, 1000);

    Proposals::answer($company, Proposals::tradesman($company), $card['id'], ['text' => 'Zavolám mu sám.']);
    Turns::drainEvents();

    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('reklamace vedle ceny: zákazník dostane jen šablonu předání, slova Báry k němu nejdou', function (bool $granted) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    GrantedAreas::install($granted);
    $complaint = ['kind' => 'handoff', 'topic_kind' => 'complaint', 'requested_discount_bp' => null, 'quote_id' => null];
    $model = FakeModel::swap([ReplyTurns::call('Omlouvám se, to je naše chyba. Vyjde to orientačně {claim:1}, {claim:2}.', [$price, $complaint])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'complaint', 'customer_notified' => true])
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
})->with(['bez povolení' => false, 's povolením' => true]);

it('volby slevy v obsahu předání drží tvar', function (mixed $options) {
    $payload = ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '0190a0a0-0000-7000-8000-000000000001', 'pending_tools' => [], 'customer_notified' => true];

    expect(fn () => (new HandoffContent)->validate([...$payload, 'discount_options' => $options], 'invalid'))->toThrow(Rejection::class);
})->with([
    'není seznam' => [['a' => ['discount_bp' => 0, 'payable' => 100, 'currency' => 'CZK']]],
    'sleva přes sto procent' => [[['discount_bp' => 10001, 'payable' => 100, 'currency' => 'CZK']]],
    'záporná sleva' => [[['discount_bp' => -1, 'payable' => 100, 'currency' => 'CZK']]],
    'částka jako text' => [[['discount_bp' => 0, 'payable' => '100', 'currency' => 'CZK']]],
    'pole navíc' => [[['discount_bp' => 0, 'payable' => 100, 'currency' => 'CZK', 'label' => 'x']]],
    'bez měny' => [[['discount_bp' => 0, 'payable' => 100]]],
]);
