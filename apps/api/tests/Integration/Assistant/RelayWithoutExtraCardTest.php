<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Sources\FollowUp\FollowUpSource;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Users\NamedMembers;

/*
 * Odpověď řemeslníka dojde zákazníkovi bez karty navíc (#830, tabulka testů v ticketu; zakladatel
 * 9. 11. 2026: „Bára to předá sama (Recommended)“, „Odpověď odejde rovnou (Recommended)“). Přes šev tahu
 * s fake modelem: navazující tah po ťuknutí a po zavření předání, první tah zákazníka. Čísla jsou řádky tabulky.
 * Navazující tah po předání slevy vedle ceny pošle odpověď vcelku (#1990, „Jedna karta na zprávu“).
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
});

const RELAY_ADVICE = 'Řemeslník už odpověděl';

const RELAY_ANSWER = 'Ano, suť vám odveze.';

const RELAY_PRICE = 'Odvoz vás vyjde na 500 Kč v úterý.';

const RELAY_TERMS = ['kind' => 'relayed_terms'];

const RELAY_DISCOUNT = ['kind' => 'relayed_discount'];

function relayHandoff(string $topic = 'other', ?int $discount = null): array
{
    return ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => $discount, 'quote_id' => null];
}

/** Řemeslník odpověděl na předání větou `$said`; vrátí místnost, navazující tah čeká ve frontě. */
function relayAnswered(Appointments $scene, string $said = FollowUpTurns::PLAIN, ?string $message = null): string
{
    $room = FollowUpTurns::room($scene->company);
    FollowUpTurns::close($scene, FollowUpTurns::handoff($scene->company, $room), $said, message: $message);

    return $room;
}

function relayQuestions(Company $company): int
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->count());
}

/** Bára se zeptala na kartě a řemeslník ťukl na možnost `$option`; vrátí místnost, navazující tah čeká ve frontě. */
function relayTapped(Appointments $scene, string $option): string
{
    $room = FollowUpTurns::room($scene->company);
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš suť?', 'options' => [$option, 'Ne']], id: 'call_ask'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, $room);
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->firstOrFail()->id);
    Proposals::answer($scene->company, $scene->workerId, $card, ['option' => $option]);
    Turns::drainEvents();

    return $room;
}

/** Obsah podkladu se slovy řemeslníka, jak ho dostala kontrola `$check`. @return array<string, mixed> */
function relayWords(Prompt $check): array
{
    return collect(ReplyTurns::checkInput($check)['facts'])->firstWhere('kind', ClaimCheck::TRADESMAN_WORDS)['content'];
}

function relayAsk(): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask');
}

it('1: odpověď bez ceny s prázdnými tvrzeními odejde zákazníkovi a karta nevznikne', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_ANSWER), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, RELAY_ANSWER])
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and(Turns::handoffs($company))->toHaveCount(1);
});

it('2: cena a termín z ťuknutí odejdou rovnou s tvrzením relayed_terms, karta nevznikne', function () {
    $company = $this->scene->company;
    $room = relayTapped($this->scene, 'Ano, 500 Kč v úterý');
    $before = FollowUpTurns::outbound($company, $room);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_PRICE, [RELAY_TERMS]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([...$before, RELAY_PRICE])
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe(['kind' => 'relayed_terms', 'rests_on' => 'tradesman_words']);
});

it('2: relayed_terms u odpovědi bez ceny odejde taky: co řekl, dokládají jeho slova sama a tvrzení kontrola neposuzuje', function () {
    $company = $this->scene->company;
    $room = relayTapped($this->scene, 'Ano');
    $before = FollowUpTurns::outbound($company, $room);
    $text = 'Ano, odvezu vám i starou podlahu.';

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call($text, [RELAY_TERMS]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([...$before, $text])
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and(ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]))->toContain('Tvrzení relayed_terms a relayed_discount v claims přeskoč: oporu nedávají a nález z nich není.')
        ->and(relayWords(ReplyTurns::checkCalls($model)[0]))->not->toHaveKey(RelayedDiscountClaim::CLAIMED);
});

it('3: totéž s odpovědí, kterou řemeslník napsal vlastními slovy', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, 'Řekni mu, že odvoz bude za 500 Kč v úterý.');

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_PRICE, [RELAY_TERMS]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, RELAY_PRICE])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('12: kontrola dostane celou jeho zprávu, i když Bára předává jen její část', function () {
    $company = $this->scene->company;
    $whole = 'Možná bych to udělal za 500, ale ještě si to promyslím.';
    $room = relayAnswered($this->scene, 'udělal za 500', $whole);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_PRICE, [RELAY_TERMS]), ReplyTurns::checkFinds('ještě si to rozmýšlí, doptej se ho'), Reply::withText('Zeptám se ho.')]);
    $check = ReplyTurns::checkCalls($model)[0];

    // Čas odpovědi nese podklad každého zdroje tahu (#1989); tady jde o obsah.
    expect(ReplyTurns::checkedClaims($check)[1]['kind'])->toBe('tradesman_words')
        ->and(array_diff_key(ReplyTurns::checkedClaims($check)[1]['content'], ['answered' => true]))->toBe(['said' => 'udělal za 500', 'message' => $whole])
        ->and(ReplyTurns::checkInstructions($check))->toContain('že si to ještě rozmýšlí')
        ->and(Turns::inputsOf(FollowUpTurns::turnPrompt($model)))->toContain('udělal za 500')->not->toContain('promyslím')
        ->and(ReplyTurns::results($model)[0][0])->toContain('doptej se ho')
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('12: kontrola uvidí i výhradu z jeho další zprávy v tomtéž tahu', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $room);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Za 500.']);
    FollowUpTurns::close($this->scene, $handoff, 'Za 500.', message: 'Ale ještě si to promyslím.');

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_PRICE, [RELAY_TERMS]), ReplyTurns::checkFinds('ještě si to rozmýšlí, doptej se ho'), Reply::withText('Zeptám se ho.')]);

    expect(array_diff_key(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[1]['content'], ['answered' => true]))->toBe(['said' => 'Za 500.', 'message' => "Za 500.\nAle ještě si to promyslím."])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('4: text přidá cenu, kterou neřekl: kontrola zastaví, zákazníkovi nic a Bára dostane další pokus', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_PRICE, [RELAY_TERMS]), ReplyTurns::checkFinds('500 Kč'), ReplyTurns::call(RELAY_ANSWER, id: 'call_retry'), ReplyTurns::checkPasses()]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain('500 Kč')
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, RELAY_ANSWER])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('4: přidaná cena neodejde, ani když by ji opakování kontroly nenašlo: u peněz platí první nález (#2381)', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_PRICE, [RELAY_TERMS]), ReplyTurns::checkFinds('500 Kč'), ReplyTurns::repeatWouldPass(Reply::withText('Zeptám se ho.'))]);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('5: sleva se správným tvrzením jde na kartu ke schválení', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, FollowUpTurns::DISCOUNT);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Slevu dostanete.', [RELAY_DISCOUNT]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::cards($company))->toHaveCount(1)
        // Že Bára tvrzení přiložila, ví kód: zapíše to přímo k jeho slovům a kontrola tvrzení nehledá.
        ->and(relayWords(ReplyTurns::checkCalls($model)[0])[RelayedDiscountClaim::CLAIMED])->toBeTrue()
        ->and(json_decode(FollowUpTurns::cards($company)[0]->payload, true)['command']['input']['reply']['text'])->toBe('Slevu dostanete.')
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('5: že Bára tvrzení o slevě přiložila, stojí jen u jeho slov, ne u jiného podkladu kontroly', function () {
    $company = Companies::create('Hájek podlahy');
    relayAnswered(Appointments::scene($company, workerId: NamedMembers::add($company, 'Jan Hájek', 'male', NamedMembers::HAJEK)->id), FollowUpTurns::DISCOUNT);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Slevu dostanete.', [RELAY_DISCOUNT]), ReplyTurns::checkPasses()]);
    $marked = array_filter(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], fn (array $fact): bool => array_key_exists(RelayedDiscountClaim::CLAIMED, $fact['content']));
    $kinds = array_column(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], 'kind');

    expect($kinds)->toContain(ClaimCheck::TRADESMAN_WORDS, ClaimCheck::SPEAKS_FOR)
        ->and(array_column($marked, 'kind'))->toBe([ClaimCheck::TRADESMAN_WORDS]);
});

it('5: sleva vedle domluveného termínu jde na kartu: známý údaj slevu nepřebije (#1990)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, FollowUpTurns::DISCOUNT);
    $agreed = $this->scene->otherCustomer()->agreed(Appointments::slot('2026-11-12 14:00'));
    BlindFake::knows($agreed, 'termín z přípravy testu; v rozhovoru je z výsledku get_job_details');

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Slevu dostanete, přijedeme {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $agreed], RELAY_DISCOUNT]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::cards($company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('6: sleva poslaná jako relayed_terms neodejde a další pokus se správným tvrzením jde na kartu', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, FollowUpTurns::DISCOUNT);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [
        ReplyTurns::call('Slevu dostanete.', [RELAY_TERMS]), ReplyTurns::checkFinds('sleva potřebuje tvrzení relayed_discount'),
        ReplyTurns::call('Slevu dostanete.', [RELAY_DISCOUNT], 'call_retry'), ReplyTurns::checkPasses(),
    ]);
    $check = ReplyTurns::checkCalls($model)[0];

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain('relayed_discount')
        ->and(ReplyTurns::checkedClaims($check)[0]['kind'])->toBe('relayed_terms')
        // Sleva bez tvrzení: u jeho slov pole není, takže ji kontrola nepustí, i když v nich je.
        ->and(relayWords($check))->not->toHaveKey(RelayedDiscountClaim::CLAIMED)
        ->and(ReplyTurns::checkInstructions($check))->toContain('Slevu, kterou dává, dokládají, když ji v nich dává a je u nich content.discount_claimed = true: tím má sleva oporu celou a z claims k ní nic nepotřebuješ. Když content.discount_claimed u jeho slov není, je sleva nález, i když ji v nich dává, a do nálezu napiš: přidej tvrzení relayed_discount.')
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::cards($company))->toHaveCount(1);
});

// Vstupy kontroly, u kterých se v živém přehrání PR #2361 spletla (24. 12. 2026; jména a zakázky přepsané): u slevy
// tvrdila, že přiložené tvrzení relayed_discount chybí (A2, D2), u „přijedu v úterý“ vytkla chybějící relayed_terms (V1).
it('vstupy z živého přehrání #2361: co kód ví o přiloženém tvrzení, stojí u jeho slov a pokyn kontroly tvrzení hledat nechce', function (string $said, string $message, string $text, array $claims, ?bool $claimed) {
    relayAnswered($this->scene, $said, $message);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call($text, $claims), ReplyTurns::checkPasses()]);
    $check = ReplyTurns::checkCalls($model)[0];
    $words = relayWords($check);

    expect([$words['said'], $words['message'], $words[RelayedDiscountClaim::CLAIMED] ?? null])->toBe([$said, $message, $claimed])
        ->and(ReplyTurns::checkInput($check)['reply'])->toBe($text)
        ->and(ReplyTurns::checkInstructions($check))->not->toContain('jen spolu s tvrzením')->not->toContain('U takové slevy bez relayed_discount');
})->with([
    'A2: sleva s tvrzením' => ['dej mu těch 10 %', 'Ano, dej mu těch 10 %.', 'Řemeslník souhlasí se slevou 10 % z nabídky na novou podlahu. Až se rozhodnete, dejte mi vědět.', [RELAY_DISCOUNT], true],
    'D2: sleva s tvrzením' => ['těch 5 % mu dej', 'Jo, těch 5 % mu dej a napiš mu to.', 'Řemeslník souhlasí se slevou 5 % z ceny u nabídky na novou podlahu.', [RELAY_DISCOUNT], true],
    'V1: termín bez tvrzení' => ['Řekni jí, že přijedu v úterý.', 'Řekni jí, že přijedu v úterý.', 'Dobrý den, řemeslník říká, že přijede v úterý.', [], null],
]);

// #1990, zakladatel 13. 12. 2026 k „Slevu jí nedávej“: „Rovnou napsat (Doporučeno)“; karta jen tam, kde se sleva dává.
it('6: odmítnutí slevy z jeho pokynu odejde rovnou s relayed_terms, karta nevznikne', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, 'Slevu jí nedávej.');
    $text = 'Pan Novák vzkazuje, že slevu bohužel dát nemůže.';

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call($text, [RELAY_TERMS]), ReplyTurns::checkPasses()]);
    $instructions = ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]);
    $describe = fn (string $name) => array_find(json_decode(app(ReplyCustomerTool::class)->definition()->parametersSchema, true)['properties']['claims']['items']['anyOf'], fn (array $branch) => $branch['properties']['kind']['enum'] === [$name])['properties']['kind']['description'];

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, $text])
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and($instructions)->toContain('Cenu, termín, dostupnost i to, že slevu nedá (třeba „slevu jí nedávej“), dokládají jeho slova sama.')
        ->and($describe('relayed_terms'))->toContain('nebo to, že slevu nedá')
        ->and($describe('relayed_discount'))->toContain('Že slevu nedá, sem nepatří, to je tvrzení relayed_terms.');
});

// #1990, zakladatel 13. 12. 2026: „Jedna karta na zprávu (Doporučeno)“: Bára se zeptá na to, co neví, a odpověď pošle
// vcelku, až to ví (review #2030 L1). Ceny bez povolení: celá odpověď jednou kartou; s povolením odejde rovnou.
it('jedna karta na zprávu: po odpovědi řemeslníka na slevu pošle Bára cenu i slevu vcelku, bez povolení cen jednou kartou', function (bool $granted) {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $price = PriceList::replyClaim($company, $this->scene->tradesman());
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde {claim:1}, {claim:2}.', [$price, relayHandoff('discount', 1000)]), Reply::withText('Tohle se už nezavolá.')]);
    Turns::run($company, $room);
    $handoff = CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->sole()->id);
    FollowUpTurns::close($this->scene, $handoff, 'Slevu jí nedávej.');
    GrantedAreas::install($granted);
    $whole = 'Pokládka vyjde 4–5 tisíc, slevu vám bohužel dát nemůžu.';

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pokládka vyjde {claim:1}, slevu vám bohužel dát nemůžu.', [$price, RELAY_TERMS]), ReplyTurns::checkPasses()]);
    $cards = array_map(fn (object $card) => json_decode($card->payload, true)['command']['input']['reply']['text'], FollowUpTurns::cards($company));

    expect(relayQuestions($company))->toBe(1)
        ->and($cards)->toBe($granted ? [] : [$whole])
        ->and(FollowUpTurns::outbound($company, $room))->toBe($granted ? [ReplyTurns::HANDOFF_TEXT, $whole] : [ReplyTurns::HANDOFF_TEXT]);
})->with(['ceny bez povolení' => false, 'ceny povolené' => true]);

it('7: tvrzení z jeho slov mimo navazující tah oporu nemá, neodejde a karta nevznikne', function (array $claim) {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $model = FakeModel::swap([ReplyTurns::call(RELAY_PRICE, [$claim]), Reply::withText('Nemám co dodat.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->not->toContain(RELAY_PRICE)
        ->and(FollowUpTurns::cards($company))->toBe([]);
})->with([
    'relayed_terms' => [RELAY_TERMS],
    'relayed_discount' => [RELAY_DISCOUNT],
]);

it('8: slova řemeslníka z jiné firmy kontrola nedostane', function () {
    $company = $this->scene->company;
    relayAnswered($this->scene, FollowUpTurns::DISCOUNT);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_ANSWER), ReplyTurns::checkPasses()]);
    $own = FollowUpTurns::turns($company)[0]->id;
    $proposal = CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->firstOrFail()->id);
    $other = Companies::create('Cizí firma');
    $input = Rooms::sms($other, '+420602333444', 'Dobrý den.');
    $foreign = app(TurnFollowUps::class)->start($other->id, AssistantMode::Customer, 'room', (string) $input->roomId, null, (string) $input->messageId, 'v', $proposal);
    $facts = fn (string $companyId, AssistantTurn $turn) => CompanyContext::run($companyId, fn () => app(FollowUpSource::class)->checkFacts($turn));

    expect($facts($other->id, $foreign))->toBe([])
        ->and(array_column($facts($company->id, CompanyContext::run($company->id, fn () => TurnRecord::query()->whereKey($own)->firstOrFail()->turn())), 'kind'))->toBe([ClaimCheck::TRADESMAN_WORDS]);
});

it('9: po ask_tradesman tvrzení handoff s tématem other druhou kartu nezaloží a zákazník dostane šablonu jednou', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $model = FakeModel::swap([relayAsk(), ReplyTurns::call('Zeptám se.', [relayHandoff()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(relayQuestions($company))->toBe(1)
        ->and(Turns::handoffs($company))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and($model->remaining())->toBe(1);
});

it('9: po ask_tradesman ani handoff other vedle jiného tvrzení druhou kartu nezaloží', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([relayAsk(), ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', [['kind' => 'info', 'topic_id' => 'company_profile'], relayHandoff()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(relayQuestions($company))->toBe(1)
        ->and(Turns::handoffs($company))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe(['Kde se bude pracovat? A na to se zeptám řemeslníka.']);
});

it('10: po ask_tradesman karta předání vznikne a dotaz se neztratí', function (string $topic, ?int $discount) {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([relayAsk(), ReplyTurns::call('Zeptám se.', [relayHandoff($topic, $discount)])]);

    Turns::run($company, $room);

    expect(relayQuestions($company))->toBe(2)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => $topic, 'requested_discount_bp' => $discount])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
})->with([
    'sleva' => ['discount', 2000],
    'sleva bez částky' => ['discount', null],
    'reklamace' => ['complaint', null],
    'termín práce' => ['work_date', null],
    'jiné téma se slevou' => ['other', 2000],
]);

it('10: vedle jiného tvrzení karta předání se slevou po ask_tradesman taky vznikne', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([relayAsk(), ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', [['kind' => 'info', 'topic_id' => 'company_profile'], relayHandoff('discount', 2000)]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000]);
});

it('10: odkaz na čekající otázku přes waiting_for slevu z předání neztratí', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([relayAsk(), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);
    $waiting = CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->firstOrFail()->id);
    Rooms::sms($company, '+420602111222', 'A dáte mi slevu 20 %?');
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting], id: 'call_wait'), ReplyTurns::call('Zeptám se.', [relayHandoff('discount', 2000)])]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000]);
});

it('9: po odkazu přes waiting_for téma other bez slevy nové předání nezaloží', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([relayAsk(), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);
    $waiting = CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->firstOrFail()->id);
    Rooms::sms($company, '+420602111222', 'Tak jak to vypadá?');
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting], id: 'call_wait'), ReplyTurns::call('Zeptám se.', [relayHandoff()])]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company))->toBe([]);
});

it('11: tvrzení handoff se neprovede, Bára dostane důvod a zákazníkovi nic nepřijde', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Předám mu to.', [relayHandoff()]), Reply::withText('Nemám co dodat.')]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)->toContain('skip_customer_reply')
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('11: na další pokus odejde jen to, co Bára napsala, bez šablony a bez nové otázky', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Předám mu to.', [relayHandoff()]), ReplyTurns::call(RELAY_ANSWER, id: 'call_retry'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, RELAY_ANSWER])
        ->and(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and($model->remaining())->toBe(0);
});

it('11: handoff vedle relayed_discount nezaloží kartu ani otázku a Bára dostane důvod', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, FollowUpTurns::DISCOUNT);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Slevu dostanete, {claim:2}.', [RELAY_DISCOUNT, relayHandoff()]), Reply::withText('Nemám co dodat.')]);

    expect(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('11: handoff třikrát: pokusy dojdou (chyba kontraktu má o volání víc), zákazník nedostane nic a řemeslník dostane předání', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);
    $handoff = fn (string $id) => ReplyTurns::call('Předám mu to.', [relayHandoff()], $id);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [$handoff('call_reply'), $handoff('call_retry'), $handoff('call_third')]);

    expect(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(2)
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse()
        ->and($model->remaining())->toBe(0);
});
