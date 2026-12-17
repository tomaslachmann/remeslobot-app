<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Dictation\Dictations;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationCorrections;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Dictation\ItemDictations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Odpovědi na otázky po domluvení (#1149, návrh §3.3–3.4): odpověď je volba z nabídky nebo
 * strukturovaná hodnota, slot se doplní, pravidla nad hodnotou proběhnou znovu a po poslední
 * otázce vznikne z doplněného bloku návrh ke schválení. Model je fake a odpověď ho nevolá.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
});

/** Hodnota času termínu 10. 3. 2027. */
function answerTime(string $time): array
{
    return ['kind' => 'time', 'day' => '2027-03-10', 'time' => $time];
}

/**
 * Termín s časem 3:00 v budoucnu: po domluvení otázka „v noci, nebo odpoledne“. Vrátí odpověď konce.
 *
 * @return TestResponse<Response>
 */
function nightAppointment(object $test): TestResponse
{
    FakeModel::swap([DictationReplies::router('appointment', DictationCorrections::NOVAK), DictationReplies::appointment(['changes' => [DictationCorrections::SURVEY, ['slot' => 'time', 'value' => answerTime('03:00')]]]), DictationReplies::appointment()]);
    $id = DictationApi::started($test, $test->token, $test->company);
    DictationApi::window($test, $test->token, $test->company, $id, 1, ['zaměření u Nováka'])->assertOk();
    DictationApi::window($test, $test->token, $test->company, $id, 2, ['zaměření u Nováka', 've tři'])->assertOk();

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

/**
 * Termín s nejasnou opravou `[who, about]` nad „u Dvořáka“, u které model navrhl `who` Dvořák.
 *
 * @return TestResponse<Response>
 */
function correctedAppointment(object $test): TestResponse
{
    return DictationCorrections::dictation($test, [], [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who', 'about'])],
    ], ['zaměření u Nováka', 'koupelna', 'ne, u Dvořáka']);
}

/**
 * @param  TestResponse<Response>  $state
 * @return TestResponse<Response>
 */
function answerFirst(object $test, TestResponse $state, ?string $slot, ?array $value = null, ?array $key = null): TestResponse
{
    return DictationApi::answer($test, $test->token, $test->company, (string) $state->json('id'), $state->json('questions.0'), $slot, $value, $key);
}

/**
 * Položka ceníku s cenou `$relation`: cena za řádek je po domluvení otázka „Kolik to dělá za jednotku?“. Model cenu
 * řekne v korunách (380), blok a odpovědi mobilu ji nesou v haléřích (38000, #2059).
 *
 * @return TestResponse<Response>
 */
function pricedItem(object $test, string $relation): TestResponse
{
    $row = ['tmp_id' => 't1', 'values' => [
        ['field' => 'item', 'value' => ['kind' => 'item', 'item_id' => $test->itemId, 'said_name' => 'vinyl']],
        ['field' => 'price', 'value' => ['kind' => 'price', 'amount' => 380, 'relation' => $relation]],
    ]];
    FakeModel::swap([DictationReplies::router('item', null), DictationReplies::withRows('item', ['new_rows' => [$row]]), DictationReplies::withRows('item')]);
    $id = DictationApi::started($test, $test->token, $test->company);
    DictationApi::window($test, $test->token, $test->company, $id, 1, ['vinyl'])->assertOk();
    DictationApi::window($test, $test->token, $test->company, $id, 2, ['vinyl', 'za tři sta osmdesát'])->assertOk();

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

it('volba z nabídky doplní slot a otázku, na kterou řemeslník odpověděl, pravidlo znovu nepoloží', function (string $time) {
    $finished = nightAppointment($this);
    expect($finished->json('questions.0.options'))->toEqual([answerTime('03:00'), answerTime('15:00')]);

    $answered = answerFirst($this, $finished, 'time', answerTime($time));

    $answered->assertOk()->assertJsonPath('questions', []);
    expect(DictationCorrections::who($answered)['value'])->toBe(DictationCorrections::NOVAK)
        ->and(collect($answered->json('slots'))->firstWhere('slot', 'time'))->toMatchArray(['state' => 'locked', 'value' => answerTime($time), 'question' => null]);
    ApiContract::matches($answered, 'POST', DictationApi::ANSWERS);
})->with(['v noci' => '03:00', 'odpoledne' => '15:00']);

it('odpověď mimo nabídnuté možnosti se odmítne a diktát zůstane, jak byl', function () {
    $finished = nightAppointment($this);

    answerFirst($this, $finished, 'time', answerTime('10:00'))->assertStatus(422)->assertJson(['code' => 'answer_not_offered']);
    answerFirst($this, $finished, 'who', answerTime('15:00'))->assertStatus(422)->assertJson(['code' => 'invalid_answer']);

    answerFirst($this, $finished, 'time', answerTime('15:00'))->assertOk()->assertJsonPath('questions', []);
});

it('na zodpovězenou otázku se odpovědět znovu nedá, opakovaný požadavek se stejným klíčem vrátí totéž', function () {
    $finished = nightAppointment($this);
    $key = IdempotencyKey::header();
    $first = answerFirst($this, $finished, 'time', answerTime('15:00'), $key)->assertOk();

    answerFirst($this, $finished, 'time', answerTime('15:00'), $key)->assertOk()->assertExactJson($first->json());
    answerFirst($this, $finished, 'time', answerTime('03:00'))->assertStatus(422)->assertJson(['code' => 'question_not_open']);
});

it('oprava: zvolený slot dostane hodnotu, kterou oprava navrhla, s předchozí hodnotou; „nic neměnit“ ji zavře', function () {
    $changed = answerFirst($this, correctedAppointment($this), 'who')->assertOk();

    expect(DictationCorrections::who($changed))->toMatchArray(['state' => 'locked', 'value' => DictationCorrections::DVORAK, 'previous_value' => DictationCorrections::NOVAK])
        ->and($changed->json('questions'))->toBe([])
        ->and(DictationCorrections::stored($this->company))->toBe([]);

    $kept = answerFirst($this, correctedAppointment($this), null)->assertOk();

    expect(DictationCorrections::who($kept)['value'])->toBe(DictationCorrections::NOVAK)
        ->and($kept->json('questions'))->toBe([]);
});

it('oprava, které odpověď na jinou opravu změnila slot, o něj přijde a bez dalšího návrhu zanikne', function () {
    $finished = DictationCorrections::dictation($this, [], [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who', 'about']), DictationCorrections::at(['who', 'time'], 0, 2)],
    ], ['zaměření u Nováka', 'koupelna', 'ne, u Dvořáka']);
    expect(array_column($finished->json('questions'), 'slots'))->toBe([['who', 'about'], ['who', 'time']]);

    $answered = answerFirst($this, $finished, 'who')->assertOk();

    expect(DictationCorrections::who($answered)['value'])->toBe(DictationCorrections::DVORAK)
        ->and($answered->json('questions'))->toBe([])
        ->and(DictationCorrections::stored($this->company))->toBe([]);
});

it('dvě opravy se stejnými sloty v různých úsecích: odpověď zavře jen opravu své otázky', function () {
    $finished = DictationCorrections::inTwoSegments($this);
    [$first, $second] = $finished->json('questions');
    expect([$first['slots'], $second['slots']])->toBe([['who', 'about'], ['who', 'about']])
        ->and($first['correction'])->not->toEqual($second['correction']);

    $answered = DictationApi::answer($this, $this->token, $this->company, (string) $finished->json('id'), $second, null)->assertOk();
    $open = array_map(fn (array $correction) => ['segment_id' => $correction['segment_id'], 'from' => $correction['from'], 'to' => $correction['to']], DictationCorrections::stored($this->company));

    expect($open)->toEqual([$first['correction']])
        ->and(array_column($answered->json('questions'), 'correction'))->toEqual([$first['correction']]);
});

it('oprava: slot, ke kterému oprava hodnotu nenavrhla, ani slot mimo otázku odpověď nezmění', function () {
    $finished = correctedAppointment($this);

    answerFirst($this, $finished, 'about')->assertStatus(422)->assertJson(['code' => 'no_proposed_value']);
    answerFirst($this, $finished, 'time')->assertStatus(422)->assertJson(['code' => 'answer_not_offered']);
    answerFirst($this, $finished, 'who', DictationCorrections::DVORAK)->assertStatus(422)->assertJson(['code' => 'answer_not_offered']);
});

it('otázka bez možností bere hodnotu, která slot doplní, ale odkaz na člověka z kontextu jen jako volbu', function () {
    FakeModel::swap([
        DictationReplies::router('appointment', null),
        DictationReplies::appointment(['changes' => [DictationCorrections::SURVEY], 'questions' => [['slot' => 'who', 'question' => 'Komu?', 'options' => []]]]),
        DictationReplies::appointment(),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertOk();
    $finished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();
    $person = ['kind' => 'person', 'person_id' => (string) Str::uuid(), 'said' => 'Novák'];

    answerFirst($this, $finished, 'who', $person)->assertStatus(422)->assertJson(['code' => 'invalid_answer']);
    // Prázdné `said` z HTTP ořízne TrimStrings na null a odmítne ho schéma; pravidla druhu hodnoty hlídá až doména.
    expect(fn () => UserContext::run($this->user->id, fn () => app(Dictations::class)->answer(
        Actor::tradesman($this->company, $this->user->id), (string) $finished->json('id'), ['who'], null, 'who', ['kind' => 'new_person', 'said' => '  '], (string) Str::uuid7(),
    )))->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe('invalid_answer'));
    $answered = answerFirst($this, $finished, 'who', DictationCorrections::DVORAK)->assertOk();

    expect(DictationCorrections::who($answered))->toMatchArray(['state' => 'locked', 'value' => DictationCorrections::DVORAK])
        ->and($answered->json('questions'))->toBe([]);
});

it('na běžící diktát se neodpovídá a cizí diktát je 404', function () {
    FakeModel::swap([DictationReplies::router('appointment', null)]);
    $id = DictationApi::started($this, $this->token, $this->company);
    $question = ['slots' => ['time'], 'correction' => null];

    DictationApi::answer($this, $this->token, $this->company, $id, $question, 'time', answerTime('15:00'))
        ->assertStatus(422)->assertJson(['code' => 'dictation_not_finished']);

    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $colleague);
    DictationApi::answer($this, $colleagueToken, $this->company, $id, $question, 'time', answerTime('15:00'))->assertNotFound();
});

it('cizí firma na skončený diktát s otázkou neodpoví: 404 a diktát zůstane, jak byl', function () {
    $finished = nightAppointment($this);
    $id = (string) $finished->json('id');
    ['token' => $otherToken, 'company' => $other] = CompanyDetailsApi::owner($this);
    $stored = fn () => CompanyContext::run($this->company, fn () => DB::table('dictations')->value('block'));
    $block = $stored();

    DictationApi::answer($this, $otherToken, $other, $id, $finished->json('questions.0'), 'time', answerTime('15:00'))->assertNotFound();
    DictationApi::answer($this, $otherToken, $this->company, $id, $finished->json('questions.0'), 'time', answerTime('15:00'))->assertNotFound();

    expect($stored())->toBe($block);
    answerFirst($this, $finished, 'time', answerTime('15:00'))->assertOk()->assertJsonPath('questions', []);
});

it('neúplná odpověď je chyba validace', function (array $body, string $field) {
    $this->withToken($this->token)->postJson("/api/companies/{$this->company}/dictations/".Str::uuid().'/answers', $body, IdempotencyKey::header())
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'bez slotů' => [['correction' => null, 'slot' => null, 'value' => null], 'slots'],
    'prázdný úsek opravy' => [['slots' => ['who'], 'correction' => [], 'slot' => null, 'value' => null], 'correction'],
]);

describe('položka ceníku', function () {
    beforeEach(function () {
        PriceList::acceptSignatures();
        $this->companyModel = Companies::find($this->company);
        $this->itemId = PriceList::confirmedItem($this->companyModel);
    });

    it('odpověď s cenou za jednotku jinou než ceník je otázka „Kterou cenu?“; po „změnit ceník“ vznikne návrh „Změň ceník“', function () {
        $finished = pricedItem($this, 'per_line');
        expect($finished->json('questions.0'))->toMatchArray(['slots' => ['rows[r1].price'], 'question' => 'Kolik to dělá za jednotku?', 'options' => []])
            ->and(collect($finished->json('slots'))->firstWhere('slot', 'rows[r1].price')['value'])->toBe(['kind' => 'price', 'amount' => 38000, 'relation' => 'per_line'])
            ->and($finished->json('proposal_ids'))->toBe([]);

        $priced = answerFirst($this, $finished, 'rows[r1].price', ['kind' => 'price', 'amount' => 38000, 'relation' => 'per_unit'])->assertOk();
        expect(array_column($priced->json('questions'), 'question'))->toBe(['Pokládka vinylu: v ceníku 350 Kč za m², v diktátu 380 Kč. Kterou cenu?'])
            ->and($priced->json('proposal_ids'))->toBe([]);

        $answered = ItemDictations::choose($this, $this->token, $this->company, $priced, 2)->assertOk();
        $proposal = Proposals::load($this->companyModel, (string) $answered->json('proposal_ids.0'));

        expect($answered->json('questions'))->toBe([])
            ->and($proposal->payload)->toEqual(['text' => 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?', 'command' => ItemDictations::change($this->itemId, 38000)]);
    });

    it('odpověď, opakovaná odpověď a opakovaný konec dají jeden návrh a pokaždé tytéž proposal_ids', function () {
        $priced = answerFirst($this, pricedItem($this, 'per_line'), 'rows[r1].price', ['kind' => 'price', 'amount' => 38000, 'relation' => 'per_unit'])->assertOk();
        $id = (string) $priced->json('id');
        $key = IdempotencyKey::header();
        $change = $priced->json('questions.0.options.2');

        $answered = answerFirst($this, $priced, 'rows[r1].price', $change, $key)->assertOk();
        $repeated = answerFirst($this, $priced, 'rows[r1].price', $change, $key)->assertOk();
        $refinished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();
        $raised = CompanyContext::run($this->company, fn () => DB::table('proposals')->where('idempotency_key', 'like', "dictation:{$id}:proposal:%")->pluck('id')->all());

        expect($answered->json('proposal_ids'))->toHaveCount(1)->toBe($raised)
            ->and($repeated->json('proposal_ids'))->toBe($raised)
            ->and($refinished->json('proposal_ids'))->toBe($raised);
    });

    it('hodnota, kterou pravidlo nebere, je nová otázka a návrh zatím nevznikne', function () {
        $answered = answerFirst($this, pricedItem($this, 'per_line'), 'rows[r1].price', ['kind' => 'price', 'amount' => 38000, 'relation' => 'unclear'])->assertOk();

        expect(array_column($answered->json('questions'), 'question'))->toBe(['Kolik to dělá za jednotku?'])
            ->and($answered->json('proposal_ids'))->toBe([]);
    });

    it('hodnota bez nabídky musí být druhu, který slot bere, podle schématu a bez odkazu', function (array $value) {
        answerFirst($this, pricedItem($this, 'per_line'), 'rows[r1].price', $value)->assertStatus(422)->assertJson(['code' => 'invalid_answer']);
    })->with([
        'jiný druh' => [['kind' => 'number', 'value' => 2]],
        'neznámé pole' => [['kind' => 'price', 'amount' => 38000, 'relation' => 'per_unit', 'vat' => 21]],
        'volba ceny od klienta' => [['kind' => 'price', 'amount' => 38000, 'relation' => 'per_unit', 'origin' => 'said']],
        'částka textem' => [['kind' => 'price', 'amount' => '380', 'relation' => 'per_unit']],
        'částka s desetinnou částí haléře' => [['kind' => 'price', 'amount' => 38000.5, 'relation' => 'per_unit']],
        'bez druhu' => [['amount' => 38000]],
    ]);
});
