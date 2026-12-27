<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Customer\InFlight\AnswersWaiting;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Na žádost, na kterou řemeslník odpověděl a zpráva s odpovědí čeká na jeho schválení, se ho Bára neptá podruhé (#1819,
 * živé přehrání PR #2361 K4d). Na „tak co ta sleva?“ se zeptala znovu ve 4 ze 6 tahů, i když čekající zprávu viděla; první
 * otázka byla dvakrát tvrzení `handoff` a dvakrát `ask_tradesman`. Stejnou žádost dělá jen totéž téma, totéž
 * procento z nástroje a tatáž verze téže nabídky v obou žádostech. Text kód nečte (ADR 0041).
 *
 * | Odpověď řemeslníka a co zákaznice chce teď | Řemeslník dostane |
 * |---|---|
 * | sleva ťuknutím (čeká karta „Poslat nabídku?“) nebo větou (čeká zpráva navazujícího tahu); táž sleva z téže nabídky | jen „Znovu píše zákazník.“, čekající zpráva čeká dál |
 * | totéž vedle jiné odpovědi | odpověď odejde, jen „Znovu píše zákazník.“ |
 * | totéž vedle věci, se kterou by odpověď šla na kartu (cena bez povolení), takže se předá jen otázkou | novou otázku, dotaz navíc se neztratí |
 * | jiné procento, žádost bez procenta, jiné téma (i s toutéž nabídkou a procentem) | novou otázku |
 * | táž sleva z téže verze téže nabídky, zákaznice má i jinou odeslanou nabídku | jen „Znovu píše zákazník.“ |
 * | totéž procento z jiné nabídky nebo z její nové verze | novou otázku |
 * | totéž procento na jinou zakázku bez nabídky, i když nabídku nenesla ani první otázka | novou otázku |
 * | táž sleva z téže nabídky, první, druhá nebo obě otázky přes `ask_tradesman` s nabídkou | jen „Znovu píše zákazník.“; Bára po `ask_tradesman` dostane fakt, že řemeslník odpověděl |
 * | totéž přes `ask_tradesman`, ale bez nabídky, z jiné nabídky, s jiným procentem, nebo s nabídkou jiného zákazníka | novou otázku |
 * | táž sleva, ale čekající zprávu nová odpověď ruší | novou otázku, čekající se stáhne |
 * | táž sleva, nová odpověď ruší čekající odpověď, ale čeká karta „Poslat nabídku?“ | jen „Znovu píše zákazník.“, karta čeká dál |
 * | táž sleva, zprávu už řemeslník schválil | novou otázku |
 *
 * Že řemeslník odpověděl a na co, vidí tah stejně po ťuknutí i po větě.
 */

uses(CleanDatabase::class);

const ARO_PHONE = '+420777555444';

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Rules::messagesDefault($this->company);
    app(EventConsumers::class)->run();
    $customer = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', ARO_PHONE, 'Dostanu slevu 10 %?');
    $this->room = $customer['room'];
    $this->customer = $customer['person'];
    $this->quote = aroQuote($this);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Odeslaná nabídka zákaznice, nebo člověka `$person`; vrátí její ID. */
function aroQuote(mixed $test, ?string $person = null): string
{
    $quote = CompanyActions::run($test->company, new CreateQuote(Jobs::create($test->company, $person ?? $test->customer), Quotes::content()))->data['quote_id'];
    expect(Quotes::run($test->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    BlindFake::knows($quote, 'nabídka z přípravy testu; v rozhovoru je id z výsledku get_job_details');

    return $quote;
}

/** @return array<string, mixed> tvrzení, že slevu (nebo jiné téma) rozhodne řemeslník */
function aroHandoff(mixed $test, ?int $discount = 1000, string $topic = 'discount', ?string $quote = null): array
{
    return ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => $discount, 'quote_id' => $quote ?? $test->quote];
}

/** @return array<string, mixed> tvrzení se slevou 10 %, které se žádné nabídky netýká */
function aroNoQuote(mixed $test): array
{
    return ['quote_id' => null, ...array_diff_key(aroHandoff($test), ['quote_id' => true])];
}

/** Volání `ask_tradesman` na slevu `$discount` z nabídky `$quote`; `null` = Bára ji neřekla. */
function aroAsk(?string $quote, ?int $discount = 1000): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Zákaznice chce slevu. Dáš jí ji?', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount ?? 0, 'quote_id' => $quote], id: 'call_ask');
}

/**
 * Bára se řemeslníka poprvé zeptá tahem s odpověďmi modelu `$replies`; vrátí ID otázky.
 *
 * @param  list<Reply|Closure>  $replies
 */
function aroAsked(mixed $test, array $replies): string
{
    FakeModel::swap($replies);
    Turns::run($test->company, $test->room);
    // Odpověď je pozdější než odeslaná nabídka i na zastavených hodinách databáze.
    Outbound::at('2026-11-09 10:30');

    return $test->asked = aroQuestions($test)[0];
}

/** @return list<string> ID otázek řemeslníkovi v pořadí vzniku */
function aroQuestions(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->orderBy('id')->pluck('id')->all());
}

/** @return list<string> texty oznámení „Znovu píše zákazník.“ */
function aroBack(mixed $test): array
{
    return array_values(array_filter(CardAnswers::notices($test->company), fn (string $text): bool => $text === TurnQuestion::CUSTOMER_BACK));
}

/**
 * Bára se zeptala na slevu 10 %, řemeslník ji dal a zpráva s ní čeká na jeho schválení; vrátí ID čekající karty.
 * `$how`: ťuknutí nebo věta k předání `$claim`, nebo odpověď na otázku `$ask` z `ask_tradesman`.
 *
 * @param  array<string, mixed>|null  $claim
 */
function aroAnswered(mixed $test, string $how, ?array $claim = null, ?Reply $ask = null): string
{
    if ($how === 'ask_tradesman') {
        CardAnswers::answer($test->scene, aroAsked($test, [$ask ?? aroAsk($test->quote), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]), ['text' => 'Ano, těch 10 % jí dej.']);
    } else {
        $handoff = aroAsked($test, [ReplyTurns::call('Zeptám se.', [$claim ?? aroHandoff($test)])]);
        $how === 'ťuknutím'
            ? CardAnswers::answer($test->scene, $handoff, ['option' => 'Po slevě 10 %: 6 300 Kč'])
            : FollowUpTurns::close($test->scene, $handoff, 'Ano, těch 10 % jí dej.');
    }
    if ($how !== 'ťuknutím') {
        FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek vám slevu 10 % dá.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    }

    return FollowUpTurns::cards($test->company)[0]->id;
}

/** Zákaznice se ozve znovu a Bára odpoví `$text` s `$claims`. */
function aroAsksAgain(mixed $test, array $claims, string $text = 'Zeptám se.', ?bool $stands = true): FakeModel
{
    Outbound::at('2026-11-09 11:00');
    Rooms::sms($test->company, ARO_PHONE, 'Tak co ta sleva, víte už něco?');
    $model = FakeModel::swap([ReplyTurns::call($text, $claims, stands: $stands), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);

    return $model;
}

/** Zákaznice se ozve znovu a Bára zavolá `ask_tradesman` (`$ask`). */
function aroAsksTradesmanAgain(mixed $test, Reply $ask): FakeModel
{
    Outbound::at('2026-11-09 11:00');
    Rooms::sms($test->company, ARO_PHONE, 'Tak co ta sleva, víte už něco?');
    $model = FakeModel::swap([$ask, Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($test->company, $test->room);

    return $model;
}

function aroStatus(mixed $test, string $card): ProposalStatus
{
    return Proposals::load($test->company, $card)->status;
}

it('táž sleva znovu, zatímco zpráva s odpovědí čeká: nová otázka nevznikne, řemeslník ví, že se zákaznice ozvala, a zpráva čeká dál', function (string $how) {
    $waiting = aroAnswered($this, $how);

    $model = aroAsksAgain($this, [aroHandoff($this)]);
    $system = FollowUpTurns::turnPrompt($model)->system;

    expect(aroQuestions($this))->toBe([$this->asked])
        ->and(aroBack($this))->toHaveCount(1)
        ->and(aroStatus($this, $waiting))->toBe(ProposalStatus::Pending)
        ->and(FollowUpTurns::cards($this->company))->toHaveCount(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        // Fakt o odpovědi vidí tah stejně, ať řemeslník ťukl, nebo odpověděl větou.
        ->and($system)->toContain('"answers_waiting_to_send":[{"id":"'.$this->asked.'","topic_kind":"discount"')->toContain(AnswersWaiting::STATUS);
})->with(['ťuknutím' => 'ťuknutím', 'větou' => 'větou', 'otázka z ask_tradesman' => 'ask_tradesman']);

it('sleva v korunách (#2444): táž částka znovu otázku nezaloží, jiná částka nebo procento ano', function (array $again, int $questions) {
    $claim = fn (array $said): array => [...aroHandoff($this, null), ...$said];
    aroAnswered($this, 'větou', $claim(['requested_discount_amount' => 500]));

    aroAsksAgain($this, [$claim($again)]);

    expect(aroQuestions($this))->toHaveCount($questions);
})->with([
    'táž částka' => [['requested_discount_amount' => 500], 1],
    'jiná částka' => [['requested_discount_amount' => 700], 2],
    'procento' => [['requested_discount_bp' => 1000], 2],
]);

it('sleva v korunách přes ask_tradesman: otázka ji nese v haléřích', function () {
    $ask = Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Zákaznice chce slevu 500 Kč. Dáš jí ji?', 'topic_kind' => 'discount', 'requested_discount_amount' => 500, 'quote_id' => $this->quote], id: 'call_ask');

    $question = Proposals::load($this->company, aroAsked($this, [$ask, Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]));

    expect($question->payload)->toMatchArray(['requested_discount_amount' => 50000, 'quote_id' => $this->quote])->not->toHaveKey('requested_discount_bp');
});

it('sleva na jinou zakázku bez nabídky je nová otázka, i když nabídku nenesla ani první', function (bool $firstHasQuote) {
    aroAnswered($this, 'větou', $firstHasQuote ? null : aroNoQuote($this));
    Jobs::create($this->company, $this->customer);

    aroAsksAgain($this, [aroNoQuote($this)]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
})->with(['první z nabídky' => true, 'první bez nabídky' => false]);

it('táž sleva znovu přes ask_tradesman: otázka nevznikne a Bára dostane fakt, že řemeslník odpověděl', function (string $how) {
    $waiting = aroAnswered($this, $how);

    $model = aroAsksTradesmanAgain($this, aroAsk($this->quote));

    expect(aroQuestions($this))->toBe([$this->asked])
        ->and(aroBack($this))->toHaveCount(1)
        ->and(aroStatus($this, $waiting))->toBe(ProposalStatus::Pending)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(OneCardPerTopic::ALREADY_ANSWERED);
})->with(['první otázka z handoff' => 'větou', 'první otázka z ask_tradesman' => 'ask_tradesman']);

it('nová věc přes ask_tradesman se neztratí: jiné procento, bez procenta, bez nabídky nebo z jiné nabídky', function (string $quote, ?int $discount) {
    aroAnswered($this, 'větou');
    $id = match ($quote) {
        'táž' => $this->quote,
        'jiná' => aroQuote($this),
        'žádná' => null,
    };

    aroAsksTradesmanAgain($this, aroAsk($id, $discount));

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
})->with(['15 %' => ['táž', 1500], 'bez procenta' => ['táž', null], 'bez nabídky' => ['žádná', 1000], 'jiná nabídka' => ['jiná', 1000]]);

it('první otázka z ask_tradesman bez nabídky: táž sleva z nabídky je nová otázka', function () {
    aroAnswered($this, 'ask_tradesman', ask: aroAsk(null));

    aroAsksAgain($this, [aroHandoff($this)]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
});

it('nabídka jiného zákazníka se v ask_tradesman bere jako neřečená: otázka ji nenese a druhá je nová', function () {
    $other = aroQuote($this, WriteCustomerScene::introduced($this->scene, 'Petr Malý', '+420777555111', 'Dobrý den.')['person']);
    aroAnswered($this, 'ask_tradesman', ask: aroAsk($other));
    expect(Proposals::load($this->company, $this->asked)->payload)->toHaveKey('requested_discount_bp', 1000)
        ->not->toHaveKey('quote_id')->not->toHaveKey('quote_revision_id');

    aroAsksTradesmanAgain($this, aroAsk($other));

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
});

it('obě žádosti jsou z téže nabídky a bez procenta: kód neví, že jde o totéž, takže vznikne nová otázka', function () {
    aroAnswered($this, 'větou', aroHandoff($this, null));

    aroAsksAgain($this, [aroHandoff($this, null)]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
});

it('vedle jiné odpovědi: ta odejde a řemeslník druhou otázku k téže slevě nedostane', function () {
    aroAnswered($this, 'větou');

    aroAsksAgain($this, [['kind' => 'info', 'topic_id' => 'company_profile'], aroHandoff($this)], 'Kde se bude pracovat? A {claim:2}.');

    expect(aroQuestions($this))->toBe([$this->asked])
        ->and(aroBack($this))->toHaveCount(1)
        ->and(array_last(FollowUpTurns::outbound($this->company, $this->room)))->toStartWith('Kde se bude pracovat?');
});

it('nová věc se neztratí: jiné procento, žádost bez procenta nebo jiné téma s toutéž nabídkou založí novou otázku', function (?int $discount, string $topic) {
    aroAnswered($this, 'větou');

    aroAsksAgain($this, [aroHandoff($this, $discount, $topic)]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
})->with(['15 %' => [1500, 'discount'], 'sleva bez procenta' => [null, 'discount'], 'termín' => [null, 'work_date'], 'jiné téma se stejným procentem' => [1000, 'complaint']]);

it('táž sleva a cena, která by šla na kartu: odpověď se předá jen otázkou, takže vznikne nová a dotaz na cenu se neztratí', function () {
    aroAnswered($this, 'větou');
    GrantedAreas::install(false);

    aroAsksAgain($this, [aroHandoff($this), ['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($this->company), 'quantity' => 12]], '{claim:1}, práh vyjde orientačně {claim:2}.');

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
});

it('totéž procento z jiné nabídky je nová otázka', function () {
    aroAnswered($this, 'větou');

    aroAsksAgain($this, [aroHandoff($this, quote: aroQuote($this))]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
});

it('zákaznice má víc odeslaných nabídek a obě žádosti nesou tutéž verzi téže nabídky: otázka nevznikne', function () {
    aroAnswered($this, 'větou');
    aroQuote($this);

    aroAsksAgain($this, [aroHandoff($this)]);

    expect(aroQuestions($this))->toBe([$this->asked])
        ->and(aroBack($this))->toHaveCount(1);
});

it('totéž procento z nové verze nabídky, odeslané až po odpovědi, je nová otázka', function () {
    aroAnswered($this, 'větou');
    Outbound::at('2026-11-09 10:45');
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dubu')))->ok())->toBeTrue()
        ->and(Quotes::run($this->company, SendQuote::direct($this->quote, 3))->ok())->toBeTrue();

    aroAsksAgain($this, [aroHandoff($this)]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
});

it('táž sleva, ale čekající zprávu nová odpověď ruší: řemeslník dostane otázku, ať nezůstane bez obojího', function () {
    $waiting = aroAnswered($this, 'větou');

    aroAsksAgain($this, [aroHandoff($this)], stands: false);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroStatus($this, $waiting))->toBe(ProposalStatus::Withdrawn);
});

it('nová odpověď ruší čekající odpověď, ale slevu nese karta „Poslat nabídku?“, kterou nestahuje: otázka nevznikne a karta čeká dál', function () {
    $waiting = aroAnswered($this, 'ťuknutím');

    aroAsksAgain($this, [aroHandoff($this)], stands: false);

    expect(aroQuestions($this))->toBe([$this->asked])
        ->and(aroBack($this))->toHaveCount(1)
        ->and(aroStatus($this, $waiting))->toBe(ProposalStatus::Pending);
});

it('zprávu už řemeslník schválil: další žádost o slevu je nová otázka', function () {
    CardAnswers::answer($this->scene, aroAnswered($this, 'větou'), ['decision' => 'approve']);

    aroAsksAgain($this, [aroHandoff($this)], stands: null);

    expect(aroQuestions($this))->toHaveCount(2);
});
