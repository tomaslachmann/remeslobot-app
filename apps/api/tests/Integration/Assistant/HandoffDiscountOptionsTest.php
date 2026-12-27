<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount\DiscountTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopics;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Sleva a reklamace mimo scénář (#64, návrh §2.2) přes šev tahu s fake modelem. Volby s dopadem na částku skládá
 * kód z `quote_id` a `requested_discount_bp` přes výpočet součtů dokladu; reklamace jde zákazníkovi jen šablonou.
 * Nabídka z `Quotes::content()` je na 7 000 Kč (neplátce, převodem).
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

/** Odeslaná nabídka zákazníka místnosti `$room` (bez něj člověka `$person`); `$draft` dostane id konceptu před odesláním. */
function discountOptionsQuote(Company $company, string $room, ?QuoteContent $content = null, ?Closure $draft = null, ?string $person = null): string
{
    $person ??= (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $id = CompanyActions::run($company, new CreateQuote(Jobs::create($company, $person), $content ?? Quotes::content()))->data['quote_id'];
    $draft?->__invoke($id);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

    return $id;
}

/**
 * Obsah nabídky z položek `[název, množství, cena za jednotku v haléřích, režim DPH, kód sazby]` (kus).
 *
 * @param  list<array{string, string, int, string, ?string}>  $lines
 */
function discountOptionsContent(array $lines, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless): QuoteContent
{
    return new QuoteContent(array_map(fn (array $line) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said'), $lines), $basis, '2026-11-05', '2026-12-05', $payment);
}

/** Plátce: práce ve 21 % (7 000 Kč) a materiál ve 12 % (1 000 Kč), bez daně nebo s daní podle `$basis`. */
function discountOptionsPayer(string $basis, PaymentMethod $payment = PaymentMethod::Cashless): QuoteContent
{
    return discountOptionsContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']], $basis, $payment);
}

/** Nová verze nabídky na 10 000 Kč; `$send` ji odešle. */
function discountOptionsRevise(Company $company, string $id, bool $send): void
{
    expect(CompanyActions::run($company, new EditQuote($id, 2, discountOptionsContent([['Pokládka vinylu', '20.000', 50000, 'non_payer', null]])))->ok())->toBeTrue();
    if ($send) {
        expect(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();
    }
}

/** Nabídka z přípravy jednotahového testu: v rozhovoru ji Bára má z výsledku get_job_details, test ten krok vynechává. */
const DISCOUNT_OPTIONS_SETUP_QUOTE = 'nabídka zákazníka z přípravy testu, tah je jeden; v rozhovoru je id z výsledku get_job_details, který test vynechává';

/**
 * Karta předání v místnosti, jak ji dá výpis aplikaci; `answer_options` jsou jen texty možností. `$quote` dá
 * `quote_id` tvrzení (`fn (Company, string $room): ?string`), bez něj odeslaná nabídka z `Quotes::content()`. Odkud fake
 * `quote_id` zná, říká test v `$known` (důvod pro {@see BlindFake::knows()}).
 */
function discountOptionsListed(mixed $test, ?int $discount, string $known, ?Closure $quote = null, int|float $amount = 0): array
{
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    $room = ReplyTurns::room($company);
    $quote = $quote === null ? discountOptionsQuote($company, $room) : $quote($company, $room);
    if ($quote !== null) {
        BlindFake::knows($quote, $known);
    }
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount, 'requested_discount_amount' => $amount, 'quote_id' => $quote]])]);
    Turns::run($company, $room);

    $list = $test->withToken($token)->getJson("/api/companies/{$company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    $card = $list->json('proposals.0');

    return [$company, $room, [...$card, 'answer_options' => array_column($card['answer_options'], 'option')]];
}

it('zákazník chce 10 %: řemeslník vidí částky po slevě 10 % a 5 % a volbu bez slevy', function () {
    [, , $card] = discountOptionsListed($this, 1000, DISCOUNT_OPTIONS_SETUP_QUOTE);

    expect($card['answer_options'])->toBe(['Po slevě 10 %: 6 300 Kč', 'Po slevě 5 %: 6 650 Kč', 'Bez slevy: 7 000 Kč'])
        ->and($card['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 1000]);
});

// Živá zkouška PR #2361: Bára četla haléře z karty jako koruny („762 300 Kč“ místo 7 623 Kč).
it('Bára dostane kartu se slevou s částkami v korunách a slevou v procentech, žádné holé číslo; ID zůstanou', function (?int $discount, ?string $requested) {
    [$company] = discountOptionsListed($this, $discount, DISCOUNT_OPTIONS_SETUP_QUOTE, fn (Company $company, string $room) => discountOptionsQuote($company, $room, discountOptionsPayer('net')));
    $tradesman = Proposals::tradesman($company);

    $payload = CompanyContext::run($company->id, fn () => app(WaitingProposals::class)->of($tradesman, 'Europe/Prague'))['open_proposals'][0]['payload'];
    $numbers = [];
    array_walk_recursive($payload, function (mixed $value) use (&$numbers): void {
        $numbers = is_int($value) || is_float($value) ? [...$numbers, $value] : $numbers;
    });

    expect($numbers)->toBe([])
        ->and($payload)->toEqual([
            'kind' => HandoffContent::NAME,
            ...array_diff_key(Turns::handoffs($company)[0]['payload'], ['requested_discount_bp' => true]),
            'requested_discount' => $requested,
            'discount_options' => ['Po slevě 10 %: 8 631 Kč s DPH', 'Po slevě 5 %: 9 110,50 Kč s DPH', 'Bez slevy: 9 590 Kč s DPH'],
        ])
        ->and($payload['quote_id'])->toBeString()
        ->and($payload['quote_revision_id'])->toBeString();
})->with(['chce 10 %' => [1000, '10 %'], 'částku neřekl' => [null, null]]);

it('volby jsou sleva, kterou zákazník chce, polovina z ní a bez slevy; neřekl-li částku, 10 % a 5 %', function (?int $discount, array $options) {
    [, , $card] = discountOptionsListed($this, $discount, DISCOUNT_OPTIONS_SETUP_QUOTE);

    expect($card['answer_options'])->toBe($options);
})->with([
    'chce 20 %' => [2000, ['Po slevě 20 %: 5 600 Kč', 'Po slevě 10 %: 6 300 Kč', 'Bez slevy: 7 000 Kč']],
    'chce 12,5 %' => [1250, ['Po slevě 12,5 %: 6 125 Kč', 'Po slevě 6,25 %: 6 562,50 Kč', 'Bez slevy: 7 000 Kč']],
    'částku neřekl' => [null, ['Po slevě 10 %: 6 300 Kč', 'Po slevě 5 %: 6 650 Kč', 'Bez slevy: 7 000 Kč']],
    'polovina z nejmenší slevy je nula' => [1, ['Po slevě 0,01 %: 6 999,30 Kč', 'Bez slevy: 7 000 Kč']],
]);

// #2444: zákazník chce slevu v korunách.
it('sleva v korunách: řemeslník vidí přesnou žádost a volby s částkou, kterou má cena klesnout, polovinou z ní a bez slevy', function (Closure $content, int|float $amount, array $options) {
    [$company, , $card] = discountOptionsListed($this, null, DISCOUNT_OPTIONS_SETUP_QUOTE, fn (Company $company, string $room) => discountOptionsQuote($company, $room, $content()), $amount);
    $tradesman = Proposals::tradesman($company);
    $payload = CompanyContext::run($company->id, fn () => app(WaitingProposals::class)->of($tradesman, 'Europe/Prague'))['open_proposals'][0]['payload'];

    expect($card['answer_options'])->toBe($options)
        ->and($card['payload'])->toMatchArray(['requested_discount_bp' => null, 'requested_discount_amount' => (int) round($amount * 100)])
        ->and($payload)->toMatchArray(['requested_discount' => SpokenAmount::of((int) round($amount * 100), 'CZK'), 'discount_options' => $options])
        ->and($payload)->not->toHaveKey('requested_discount_amount');
})->with([
    'neplátce, 500 Kč' => [fn () => Quotes::content(), 500, ['Po slevě 500 Kč: 6 500 Kč', 'Po slevě 250 Kč: 6 750 Kč', 'Bez slevy: 7 000 Kč']],
    'plátce, 500 Kč z ceny s DPH' => [fn () => discountOptionsPayer('net'), 500, ['Po slevě 500 Kč: 9 090 Kč s DPH', 'Po slevě 250 Kč: 9 340 Kč s DPH', 'Bez slevy: 9 590 Kč s DPH']],
    'částka s haléři: sleva je řádek, vyjde přesně' => [fn () => Quotes::content(), 333.33, ['Po slevě 333,33 Kč: 6 666,67 Kč', 'Po slevě 166,66 Kč: 6 833,34 Kč', 'Bez slevy: 7 000 Kč']],
]);

it('sleva v korunách větší než cena: žádost je na kartě a řemeslník odpoví vlastními slovy', function () {
    [, , $card] = discountOptionsListed($this, null, DISCOUNT_OPTIONS_SETUP_QUOTE, amount: 7000.01);

    expect($card['answer_options'])->toBe([])
        ->and($card['payload'])->toMatchArray(['requested_discount_amount' => 700001]);
});

it('procenta i koruny najednou: výše se bere jako neřečená', function () {
    [, , $card] = discountOptionsListed($this, 2000, DISCOUNT_OPTIONS_SETUP_QUOTE, amount: 500);

    expect($card['payload'])->toMatchArray(['requested_discount_bp' => null])->not->toHaveKey('requested_discount_amount')
        ->and($card['answer_options'][0])->toBe('Po slevě 10 %: 6 300 Kč');
});

it('ťuknutí na volbu v korunách: nová verze nabídky na haléř podle volby a karta k odeslání', function () {
    [$company, , $card] = discountOptionsListed($this, null, DISCOUNT_OPTIONS_SETUP_QUOTE, fn (Company $company, string $room) => $this->quote = discountOptionsQuote($company, $room, discountOptionsPayer('net')), 500);

    expect(Proposals::answer($company, Proposals::tradesman($company), $card['id'], ['option' => 'Po slevě 500 Kč: 9 090 Kč s DPH'])->ok())->toBeTrue();
    Turns::drainEvents();

    $revision = Quotes::revision($company, $this->quote);
    expect([$revision->revision_no, $revision->totals['payable'], $revision->sent_at])->toBe([2, 909000, null])
        // Ceny položek zůstávají; 500 Kč s DPH se mezi sazby dělí podle ceny s DPH: 364,97 Kč ve 21 % a 52,13 Kč ve 12 %.
        ->and(array_map(fn (array $line) => [$line['name'], $line['unit_price'], $line['vat_code']], Quotes::lines($company, $this->quote)))->toBe([['Pokládka vinylu', 35000, 'standard'], ['Lišty', 10000, 'reduced'], ['Sleva 500 Kč s DPH (21 %)', -36497, 'standard'], ['Sleva 500 Kč s DPH (12 %)', -5213, 'reduced']])
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->count()))->toBe(1);
});

it('částky počítá výpočet dokladu: hotovost se zaokrouhlí na koruny, bezhotovostně zůstanou haléře', function (PaymentMethod $payment, array $options) {
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35050, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05', $payment);
    [, , $card] = discountOptionsListed($this, 500, DISCOUNT_OPTIONS_SETUP_QUOTE, fn (Company $company, string $room) => discountOptionsQuote($company, $room, $content));

    expect($card['answer_options'])->toBe($options);
})->with([
    'hotově' => [PaymentMethod::Cash, ['Po slevě 5 %: 6 660 Kč', 'Po slevě 2,5 %: 6 835 Kč', 'Bez slevy: 7 010 Kč']],
    'převodem' => [PaymentMethod::Cashless, ['Po slevě 5 %: 6 659,50 Kč', 'Po slevě 2,5 %: 6 834,75 Kč', 'Bez slevy: 7 010 Kč']],
]);

it('volby počítá výpočet dokladu: DPH po sazbách, ceny s daní i bez ní, sleva jednou z celé ceny', function (Closure $content, array $options) {
    [, , $card] = discountOptionsListed($this, 1000, DISCOUNT_OPTIONS_SETUP_QUOTE, fn (Company $company, string $room) => discountOptionsQuote($company, $room, $content()));

    expect($card['answer_options'])->toBe($options);
})->with([
    'plátce, 21 % a 12 %, převodem' => [fn () => discountOptionsPayer('net'), ['Po slevě 10 %: 8 631 Kč s DPH', 'Po slevě 5 %: 9 110,50 Kč s DPH', 'Bez slevy: 9 590 Kč s DPH']],
    'plátce, 21 % a 12 %, hotově' => [fn () => discountOptionsPayer('net', PaymentMethod::Cash), ['Po slevě 10 %: 8 631 Kč s DPH', 'Po slevě 5 %: 9 111 Kč s DPH', 'Bez slevy: 9 590 Kč s DPH']],
    'plátce, ceny s daní' => [fn () => discountOptionsPayer('gross'), ['Po slevě 10 %: 7 200 Kč s DPH', 'Po slevě 5 %: 7 600 Kč s DPH', 'Bez slevy: 8 000 Kč s DPH']],
    'přenesená daňová povinnost: daň odvede zákazník' => [fn () => discountOptionsContent([['Pokládka vinylu', '20.000', 35000, 'reverse_charge_92e', null]]), ['Po slevě 10 %: 6 300 Kč bez DPH', 'Po slevě 5 %: 6 650 Kč bez DPH', 'Bez slevy: 7 000 Kč bez DPH']],
    'tři položky po 333,33 Kč: sleva se zaokrouhlí jednou' => [fn () => discountOptionsContent(array_fill(0, 3, ['Montáž', '1.000', 33333, 'non_payer', null])), ['Po slevě 10 %: 899,99 Kč', 'Po slevě 5 %: 949,99 Kč', 'Bez slevy: 999,99 Kč']],
]);

it('volby jsou z poslední odeslané verze: koncept nad ní je nemění, odeslaná druhá verze ano', function (bool $send, array $options) {
    [, , $card] = discountOptionsListed($this, 1000, 'nabídka z přípravy testu i s konceptem nebo odeslanou verzí 2, tah je jeden; v rozhovoru je id z výsledku get_job_details', function (Company $company, string $room) use ($send) {
        $id = discountOptionsQuote($company, $room);
        discountOptionsRevise($company, $id, $send);

        return $id;
    });

    expect($card['answer_options'])->toBe($options);
})->with([
    'koncept verze 2' => [false, ['Po slevě 10 %: 6 300 Kč', 'Po slevě 5 %: 6 650 Kč', 'Bez slevy: 7 000 Kč']],
    'odeslaná verze 2' => [true, ['Po slevě 10 %: 9 000 Kč', 'Po slevě 5 %: 9 500 Kč', 'Bez slevy: 10 000 Kč']],
]);

it('tabulka sazeb se po odeslání změnila zpětně: volby nejsou, nová verze by na jejich částku nevyšla', function () {
    $company = Companies::create('Hájek podlahy');
    $id = discountOptionsQuote($company, ReplyTurns::room($company), discountOptionsPayer('net'));
    // Zápis vlastníka do sdílené tabulky sazeb úklid nečistí: transakce s rollbackem a čtení týmž spojením.
    $owner = DB::connection(Connections::OWNER);
    $default = DB::getDefaultConnection();
    $owner->beginTransaction();
    DB::setDefaultConnection(Connections::OWNER);
    try {
        $owner->table('vat_rates')->where('code', 'standard')->update(['rate_bp' => 2300]);
        $changed = VatRateSchedule::fromTable()->rateBp('standard', LocalDate::fromString('2026-11-05'));
        $fields = CompanyContext::run($company->id, fn () => app(DiscountTopic::class)->questionFields(new PercentDiscount(1000), $id));
    } finally {
        DB::setDefaultConnection($default);
        $owner->rollBack();
    }

    expect($changed)->toBe(2300)
        ->and(array_column($fields[HandoffContent::DISCOUNT_OPTIONS] ?? [], 'payable'))->toBe([]);
});

it('čeká karta se slevou a odejde nová verze nabídky: řemeslník dostane novou kartu s novými částkami', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $id = discountOptionsQuote($company, $room);
    BlindFake::knows($id, 'nabídka z přípravy testu; oba tahy téže vteřiny, paměť nástrojů první tah nepřehraje; v rozhovoru je id z výsledku get_job_details');
    $claims = [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $id]];
    FakeModel::swap([ReplyTurns::call('Zeptám se.', $claims)]);
    Turns::run($company, $room);
    discountOptionsRevise($company, $id, send: true);
    Rooms::sms($company, '+420777123456', 'A jak je to se slevou?');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', $claims)]);

    Turns::run($company, $room);

    expect(array_map(fn (array $handoff) => array_column($handoff['payload']['discount_options'], 'payable'), Turns::handoffs($company)))
        ->toBe([[630000, 665000, 700000], [900000, 950000, 1000000]]);
});

it('volby nejsou z nabídky, jejíž částku zákazníkovi nejde říct', function (Closure $quote) {
    [, , $card] = discountOptionsListed($this, 1000, 'test chyby: nabídka z přípravy, jejíž částku zákazníkovi nejde říct (nesedící součty, jiného zákazníka, odmítnutá, po platnosti); fake ji posílá schválně', $quote);

    expect($card['answer_options'])->toBe([])
        ->and($card['payload'])->not->toHaveKey('discount_options');
})->with([
    'uložené součty verze nesedí s výpočtem' => [fn (Company $company, string $room) => discountOptionsQuote($company, $room, draft: function (string $id) use ($company) {
        expect(CompanyActions::run($company, new RunStatement("update quote_revisions set totals = jsonb_set(totals, '{payable}', '1') where quote_id = ?", [$id]))->ok())->toBeTrue();
    })],
    'nabídka jiného zákazníka' => [fn (Company $company, string $room) => discountOptionsQuote($company, $room, person: People::create($company, 'Jana Dvořáková', '602111222'))],
    'odmítnutá' => [function (Company $company, string $room) {
        $id = discountOptionsQuote($company, $room);
        expect(CompanyActions::run($company, new RunStatement('update quotes set state = ? where id = ?', [Quote::DECLINED, $id]))->ok())->toBeTrue();

        return $id;
    }],
    'po dni platnosti' => [function (Company $company, string $room) {
        $id = discountOptionsQuote($company, $room);
        test()->travelTo(CarbonImmutable::parse('2026-12-06 08:00', 'Europe/Prague'));

        return $id;
    }],
]);

it('sleva bez nabídky volby nemá: řemeslník odpoví vlastními slovy', function () {
    [, , $card] = discountOptionsListed($this, 1000, 'bez nabídky: tvrzení quote_id nenese', fn () => null);

    expect($card['answer_options'])->toBe([])
        ->and($card['payload'])->not->toHaveKey('discount_options');
});

it('ťuknutí na volbu bez slevy Bára předá zákazníkovi: vstupem navazujícího tahu jsou slova volby', function () {
    [$company, , $card] = discountOptionsListed($this, 1000, DISCOUNT_OPTIONS_SETUP_QUOTE);

    Proposals::answer($company, Proposals::tradesman($company), $card['id'], ['option' => 'Bez slevy: 7 000 Kč']);
    Turns::drainEvents();
    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek slevu bohužel nedá.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    expect(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0])->toMatchArray(['body' => 'Bez slevy: 7 000 Kč', 'from' => 'tradesman_answer'])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('ťuknutí na volbu se slevou: zákazníkovi ji doručí jen karta k odeslání nové verze, navazující tah nevznikne (#1819)', function () {
    [$company, , $card] = discountOptionsListed($this, 1000, DISCOUNT_OPTIONS_SETUP_QUOTE);

    Proposals::answer($company, Proposals::tradesman($company), $card['id'], ['option' => 'Po slevě 5 %: 6 650 Kč']);
    Turns::drainEvents();

    // Dřív k ní navazující tah přidal druhou kartu `customer_reply` se zprávou o téže slevě (živé přehrání #2336, K4c).
    expect(array_map(fn (object $card) => json_decode($card->payload, true)['command']['type'], FollowUpTurns::cards($company)))->toBe(['send_quote']);
    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('vlastní slova u předání zůstávají na rozhovoru s řemeslníkem: navazující tah nevznikne', function () {
    [$company, , $card] = discountOptionsListed($this, 1000, DISCOUNT_OPTIONS_SETUP_QUOTE);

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

it('reklamace se slevou a cenou v jedné odpovědi: jen šablona a jedna karta reklamace, kontrola se nevolá', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true);
    $price = ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($company), 'quantity' => 12];
    $discount = ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 3000, 'quote_id' => null];
    $complaint = ['kind' => 'handoff', 'topic_kind' => 'complaint', 'requested_discount_bp' => null, 'quote_id' => null];
    $model = FakeModel::swap([ReplyTurns::call('Mrzí mě to, je to naše chyba. Vyjde to orientačně {claim:1}, {claim:2} a {claim:3}.', [$price, $discount, $complaint])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'complaint', 'customer_notified' => true])
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(0)
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
});

it('témata předání jsou přesně témata rozhodnutí a téma, které registr nezná, text Báry nepustí', function () {
    $names = app(HandoffTopics::class)->names();
    $topics = DecisionTopic::TOPICS;
    sort($names);
    sort($topics);

    expect($names)->toBe($topics)
        ->and(app(HandoffClaim::class)->withholdsReply(['topic_kind' => 'unknown_topic']))->toBeTrue();
});

it('volby slevy v obsahu předání drží tvar', function (mixed $options) {
    $payload = ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '0190a0a0-0000-7000-8000-000000000001', 'pending_tools' => [], 'customer_notified' => true];

    expect(fn () => (new HandoffContent)->validate([...$payload, 'discount_options' => $options], 'invalid'))->toThrow(Rejection::class);
})->with([
    'není seznam' => [['a' => ['discount_bp' => 0, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'sleva přes sto procent' => [[['discount_bp' => 10001, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'záporná sleva' => [[['discount_bp' => -1, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'procenta i koruny' => [[['discount_bp' => 1000, 'discount_amount' => 100, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'nula korun' => [[['discount_amount' => 0, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'bez slevy i v korunách' => [[['discount_bp' => 0, 'discount_amount' => 100, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'žádná sleva' => [[['payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]],
    'částka jako text' => [[['discount_bp' => 0, 'payable' => '100', 'currency' => 'CZK', 'tax_note' => '']]],
    'pole navíc' => [[['discount_bp' => 0, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '', 'label' => 'x']]],
    'bez měny' => [[['discount_bp' => 0, 'payable' => 100, 'tax_note' => '']]],
    'bez poznámky k dani' => [[['discount_bp' => 0, 'payable' => 100, 'currency' => 'CZK']]],
    'poznámka k dani jako číslo' => [[['discount_bp' => 0, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => 21]]],
]);
