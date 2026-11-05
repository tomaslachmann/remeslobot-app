<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CistaDatabaze;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Persona\FixedPersonas;

/*
 * Oprava, která jmenuje víc slotů, je po domluvení otázka (#268, rozhodnutí manažera k PR #466):
 * cituje řečený úsek, jako možnosti nabídne jmenované sloty s navrženou hodnotou, jedna oprava je
 * jedna otázka a oprava, kterou pozdější průchod platně vyřešil, otázku nemá.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
});

const CORRECTION_NOVAK = ['kind' => 'new_person', 'said' => 'Novák'];

const CORRECTION_DVORAK = ['kind' => 'new_person', 'said' => 'Dvořák'];

/** Segmenty diktátu, ve kterém `who` ztuhne po druhém okně a oprava přijde ve třetím. */
const CORRECTION_TEXTS = ['zaměření u Nováka', 'koupelna', 'ne, u Dvořáka'];

/**
 * Oprava se sloty `$slots` v segmentu `s3` nad „u Dvořáka“.
 *
 * @param  list<string>  $slots
 * @return array{slots: list<string>, segment_id: string, from: int, to: int}
 */
function correctionAt(array $slots, int $from = 4, int $to = 13, string $segment = 's3'): array
{
    return ['slots' => $slots, 'segment_id' => $segment, 'from' => $from, 'to' => $to];
}

/**
 * Diktát se třemi okny: Router s `who`, okno beze změny (`who` ztuhne) a třetí okno z `$third`;
 * pak konec s odpovědí finálního průchodu `$final`. Vrátí otázky po domluvení.
 *
 * @param  array<string, mixed>  $third
 * @param  array<string, mixed>  $final
 * @return list<array<string, mixed>>
 */
function correctionQuestions(mixed $test, array $third, array $final = []): array
{
    FakeModel::swap([
        DictationReplies::router('appointment', CORRECTION_NOVAK),
        DictationReplies::appointment(),
        DictationReplies::appointment($third),
        DictationReplies::appointment($final),
    ]);
    $id = DictationApi::started($test, $test->token, $test->company);
    foreach ([1, 2, 3] as $seq) {
        DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice(CORRECTION_TEXTS, 0, $seq))->assertJsonPath('outcome', 'processed');
    }

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk()->json('questions');
}

it('dvě různé opravy v jednom okně dají dvě otázky s citací úseku a jmény slotů', function () {
    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'], 0, 2), correctionAt(['who', 'time', 'about'])]]);

    expect(array_column($questions, 'question'))->toBe([
        'Slyšela jsem „ne“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?',
        'Slyšela jsem „u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, kdy, nebo k čemu?',
    ])->and(array_column($questions, 'slots'))->toBe([['who', 'about'], ['who', 'time', 'about']]);
});

it('otázka nabídne jmenované sloty s hodnotou, kterou model navrhl, a návrh se uloží u diktátu', function () {
    $questions = correctionQuestions($this, [
        'changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]],
        'corrections' => [correctionAt(['who', 'about'])],
    ]);

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['options'])->toEqual([['slot' => 'who', 'value' => CORRECTION_DVORAK, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]])
        ->and(CompanyContext::run($this->company, fn () => json_decode((string) DB::table('dictations')->value('corrections'), true)))->toEqual([[
            'slots' => ['who', 'about'], 'segment_id' => 's3', 'from' => 4, 'to' => 13, 'quote' => 'u Dvořáka',
            'options' => [['slot' => 'who', 'value' => CORRECTION_DVORAK, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]],
        ]]);
});

it('stejná oprava v okně i ve finálním průchodu dá jednu otázku', function () {
    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'])]], ['corrections' => [correctionAt(['who', 'about'], 4, 12)]]);

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['question'])->toBe('Slyšela jsem „u Dvořák“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?');
});

it('opravu, kterou finální průchod platně vyřešil, otázka nemá', function () {
    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'])]], [
        'changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]],
        'corrections' => [correctionAt(['who'])],
    ]);

    expect($questions)->toBe([]);
});

it('oprava jednoho slotu, kterou stabilizátor nepřijal (bez změny), otázku nevyřeší', function () {
    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'])]], ['corrections' => [correctionAt(['who'])]]);

    expect(array_column($questions, 'slots'))->toBe([['who', 'about']]);
});

it('oprava s rozsahem mimo segment se zeptá bez citace, řemeslník o ni nepřijde', function () {
    expect(array_column(correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'], 4, 99)]]), 'question'))
        ->toBe(['Slyšela jsem opravu, ale nevím, čeho se týká. Mám změnit komu, nebo k čemu?']);
});

it('sloveso otázky na opravu je v rodu persony parťáka', function () {
    FixedPersonas::use(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));

    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'])]]);

    expect(array_column($questions, 'question'))->toBe(['Slyšel jsem „u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?']);
});

it('oprava s neplatným segmentem se sloučí s pozdější platnou se stejnými sloty', function () {
    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'], segment: 's9')]], ['corrections' => [correctionAt(['who', 'about'])]]);

    expect(array_column($questions, 'question'))->toBe(['Slyšela jsem „u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?'])
        ->and($questions[0]['correction'])->toBe(['segment_id' => 's3', 'from' => 4, 'to' => 13]);
});

it('změna kandidáta jmenovaného v nejasné opravě blok nezmění, hodnota zůstane jako návrh', function (array $slots, string $text, array $options) {
    FakeModel::swap([
        DictationReplies::router('appointment', null),
        DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')]]]),
        DictationReplies::appointment([
            'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
            'corrections' => [correctionAt($slots, 7, 17, 's2')],
        ]),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření', 'lišty, ne obklady'])->assertOk();

    $finished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();

    $about = collect($finished->json('slots'))->firstWhere('slot', 'about');
    expect($about['value'])->toBe(DictationReplies::about('lišty'))
        ->and($about['previous_value'])->toBeNull()
        ->and($finished->json('questions.0.question'))->toBe($text)
        ->and($finished->json('questions.0.options'))->toEqual($options)
        ->and(CompanyContext::run($this->company, fn () => json_decode((string) DB::table('dictations')->value('corrections'), true))[0]['options'][0])
        ->toEqual(['slot' => 'about', 'value' => DictationReplies::about('obklady'), 'cleared' => false]);
})->with([
    'víc slotů' => [['about', 'time'], 'Slyšela jsem „ne obklady“, ale nevím, čeho se to týká. Mám změnit k čemu, nebo kdy?', [['slot' => 'about', 'value' => DictationReplies::about('obklady'), 'cleared' => false], ['slot' => 'time', 'value' => null, 'cleared' => false]]],
    'jeden slot druhu věty' => [['about', 'quantity'], 'Slyšela jsem „ne obklady“. Mám podle toho změnit k čemu?', []],
]);

/*
 * Slot jmenovaný v otevřené opravě neztuhne, dokud oprava není vyřešená (review 4, rozhodnutí
 * manažera k PR #466). Segment `s2` je „ne, u Dvořáka“, nejasná oprava jde nad „u Dvořáka“.
 */

const HELD_TEXTS = ['zaměření u Nováka', 'ne, u Dvořáka', 'u Dvořáka', 'koupelna'];

/** Nejasná oprava `[who, about]` nad „u Dvořáka“ v `s2`, jak ji vrátí druhé okno. */
function heldAmbiguous(bool $proposal = false): Reply
{
    return DictationReplies::appointment([
        'changes' => $proposal ? [['slot' => 'who', 'value' => CORRECTION_DVORAK]] : [],
        'corrections' => [correctionAt(['who', 'about'], segment: 's2')],
    ]);
}

/**
 * Diktát, kde první okno je Router s `who`, další okna dostanou odpovědi `$replies` a konec poslední
 * z nich. Vrátí stav `who` po každém okně a odpověď konce.
 *
 * @param  list<Reply>  $replies
 * @return array{list<string>, TestResponse<Response>}
 */
function heldDictation(mixed $test, array $replies): array
{
    FakeModel::swap([DictationReplies::router('appointment', CORRECTION_NOVAK), ...$replies]);
    $id = DictationApi::started($test, $test->token, $test->company);
    $states = [];
    foreach (range(1, count($replies)) as $seq) {
        $slots = DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice(HELD_TEXTS, 0, $seq))->assertOk()->json('slots');
        $states[] = collect($slots)->firstWhere('slot', 'who')['state'];
    }

    return [$states, DictationApi::finish($test, $test->token, $test->company, $id)];
}

/**
 * @param  TestResponse<Response>  $finished
 * @return array<string, mixed>
 */
function heldWho(TestResponse $finished): array
{
    return collect($finished->assertOk()->json('slots'))->firstWhere('slot', 'who');
}

/** @return list<string> důvody zahozených položek tahů diktátu */
function heldDiscards(string $company, string $slot): array
{
    return CompanyContext::run($company, fn () => DB::connection(Connections::LOG)->table('assistant_turn_steps')->where('kind', 'discard')->where('slot', $slot)->orderBy('created_at')->orderBy('seq')->pluck('discard_reason')->all(), Connections::LOG);
}

/** @return list<array<string, mixed>> */
function storedCorrections(string $company): array
{
    return CompanyContext::run($company, fn () => json_decode((string) DB::table('dictations')->value('corrections'), true));
}

it('finální průchod vyřeší opravu nad týmž úsekem: slot do té doby neztuhl', function () {
    [$states, $finished] = heldDictation($this, [
        heldAmbiguous(),
        DictationReplies::appointment(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]], 'corrections' => [correctionAt(['who'], segment: 's2')]]),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(heldWho($finished)['value'])->toBe(CORRECTION_DVORAK)
        ->and(heldDiscards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and($finished->json('questions'))->toBe([]);
});

it('pozdější změna bez opravy slot změní a otázka zůstane', function () {
    [$states, $finished] = heldDictation($this, [
        heldAmbiguous(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]]]),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(heldWho($finished)['value'])->toBe(CORRECTION_DVORAK)
        ->and(heldWho($finished)['state'])->toBe('candidate')
        ->and(heldDiscards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who', 'about']]);
});

it('platná oprava v novém segmentu slot změní; otázka zůstane, jen když návrh byl jiný nebo žádný', function (bool $proposal, array $questions) {
    [$states, $finished] = heldDictation($this, [
        heldAmbiguous($proposal),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]], 'corrections' => [correctionAt(['who'], 0, 9, 's3')]]),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(heldWho($finished)['value'])->toBe(CORRECTION_DVORAK)
        ->and(heldDiscards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and(array_column($finished->json('questions'), 'slots'))->toBe($questions);
})->with([
    'stejný návrh' => [true, []],
    'bez návrhu' => [false, [['who', 'about']]],
]);

it('vyřešená oprava slot přestane držet a další okno ho nechá ztuhnout', function () {
    [$states] = heldDictation($this, [
        heldAmbiguous(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]], 'corrections' => [correctionAt(['who'], segment: 's2')]]),
        DictationReplies::appointment(),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate', 'frozen']);
});

it('zadržení nezahodí platnou opravu ztuhlého slotu ve stejném průchodu', function () {
    $questions = correctionQuestions($this, [
        'changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]],
        'corrections' => [correctionAt(['who']), correctionAt(['who', 'about'], 0, 2)],
    ]);
    $who = collect(CompanyContext::run($this->company, fn () => json_decode((string) DB::table('dictations')->value('block'), true))['slots'])->firstWhere('slot', 'who');

    expect($who['value'])->toBe(CORRECTION_DVORAK)
        ->and($who['previous_value'])->toBe(CORRECTION_NOVAK)
        ->and($questions)->toBe([])
        ->and(storedCorrections($this->company)[0]['slots'])->toBe(['who', 'about']);
});

it('nový řádek u druhu věty bez řádků konec diktátu neshodí', function () {
    FakeModel::swap([
        DictationReplies::router('invoice', CORRECTION_NOVAK),
        DictationReplies::invoice([
            'sentence_kind' => 'appointment',
            'new_rows' => [['tmp_id' => 't1', 'values' => [['field' => 'quantity', 'value' => ['kind' => 'number', 'value' => 2]]]]],
            'corrections' => [correctionAt(['who', RowSlot::newRowKey('t1', 'quantity')], 0, 2, 's2')],
        ]),
        DictationReplies::appointment(['sentence_kind' => 'invoice']),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['faktura Novák'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['faktura Novák', 'ne, dvakrát'])->assertOk();

    $finished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();

    expect(storedCorrections($this->company)[0]['slots'])->toBe(['who'])
        ->and(array_column($finished->json('questions'), 'question'))->toBe(['Slyšela jsem „ne“. Mám podle toho změnit komu?'])
        ->and(heldDiscards($this->company, RowSlot::newRowKey('t1', 'quantity')))->toContain('unknown_slot');
});

it('zastaralou otázku nepoloží, ani když má hodnota od modelu klíče v jiném pořadí než uložený návrh', function () {
    [, $finished] = heldDictation($this, [
        heldAmbiguous(true),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => ['said' => 'Dvořák', 'kind' => 'new_person']]], 'corrections' => [correctionAt(['who'], 0, 2, 's2')]]),
    ]);

    expect($finished->assertOk()->json('questions'))->toBe([]);
});

it('finální průchod bez návrhu nepřepíše návrh z dřívějšího okna', function () {
    correctionQuestions($this, [
        'changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]],
        'corrections' => [correctionAt(['who', 'about'])],
    ], ['corrections' => [correctionAt(['who', 'about'])]]);

    expect(storedCorrections($this->company)[0]['options'][0])->toEqual(['slot' => 'who', 'value' => CORRECTION_DVORAK, 'cleared' => false]);
});

it('co zadržení zahodilo, zapíše do tahu a nenavrhne', function () {
    correctionQuestions($this, [
        'changes' => [
            ['slot' => 'who', 'value' => DictationReplies::about('Dvořák')],
            ['slot' => 'about', 'value' => DictationReplies::about('koupelna')],
            ['slot' => 'about', 'value' => DictationReplies::about('kuchyň')],
        ],
        'corrections' => [correctionAt(['who', 'about'])],
    ]);

    expect(heldDiscards($this->company, 'who'))->toBe(['correction_multiple_slots', 'wrong_value_kind'])
        ->and(heldDiscards($this->company, 'about'))->toBe(['correction_multiple_slots', 'conflicting_entries'])
        ->and(array_column(storedCorrections($this->company)[0]['options'], 'value'))->toBe([null, null]);
});

it('návrh smazat slot má příznak, blok se nezmění', function () {
    $questions = correctionQuestions($this, [
        'changes' => [['slot' => 'who', 'value' => ['kind' => 'clear']]],
        'corrections' => [correctionAt(['who', 'about'])],
    ]);

    expect($questions[0]['options'])->toEqual([['slot' => 'who', 'value' => null, 'cleared' => true], ['slot' => 'about', 'value' => null, 'cleared' => false]]);
    $who = collect(CompanyContext::run($this->company, fn () => json_decode((string) DB::table('dictations')->value('block'), true))['slots'])->firstWhere('slot', 'who');
    expect($who['value'])->toBe(CORRECTION_NOVAK);
});
