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

it('pozdější změna bez opravy slot změní; oprava bez návrhu zaniká a slot může ztuhnout', function () {
    [$states, $finished] = heldDictation($this, [
        heldAmbiguous(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]]]),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(heldWho($finished)['value'])->toBe(CORRECTION_DVORAK)
        ->and(heldWho($finished)['state'])->toBe('frozen')
        ->and(heldDiscards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and($finished->json('questions'))->toBe([])
        ->and(storedCorrections($this->company))->toBe([]);
});

it('platná oprava v novém segmentu slot změní a znovu se neptá, ať návrh byl, nebo ne', function (bool $proposal) {
    [$states, $finished] = heldDictation($this, [
        heldAmbiguous($proposal),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => CORRECTION_DVORAK]], 'corrections' => [correctionAt(['who'], 0, 9, 's3')]]),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(heldWho($finished)['value'])->toBe(CORRECTION_DVORAK)
        ->and(heldDiscards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and($finished->json('questions'))->toBe([]);
})->with([
    'stejný návrh' => [true],
    'bez návrhu' => [false],
]);

it('oprava otevřená i po konci slot drží: v hotovém bloku zůstane kandidátem a otázka se položí', function () {
    [$states, $finished] = heldDictation($this, [heldAmbiguous(), DictationReplies::appointment(), DictationReplies::appointment()]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(heldWho($finished)['state'])->toBe('candidate')
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who', 'about']]);
});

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
        ->and(storedCorrections($this->company))->toBe([]);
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

it('slot, který návrh už drží, vypadne i s klíči hodnoty v jiném pořadí, otázka zůstane na druhý', function () {
    [, $finished] = heldDictation($this, [
        DictationReplies::appointment([
            'changes' => [['slot' => 'who', 'value' => ['said' => 'Novák', 'kind' => 'new_person']], ['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
            'corrections' => [correctionAt(['who', 'about'], segment: 's2')],
        ]),
        DictationReplies::appointment(),
    ]);

    expect(array_column($finished->assertOk()->json('questions'), 'slots'))->toBe([['about']]);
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

/*
 * Slot, který se změnil nebo už návrh drží, z opravy vypadne a bez návrhu oprava zaniká (review 5,
 * rozhodnutí manažera k PR #466): řemeslníkova oprava se neztratí a zastaralý návrh nic nepřepíše.
 */

const CORRECTION_LATER_TIME = ['kind' => 'time', 'day' => '2027-03-10', 'time' => '15:00'];

/**
 * Termín: první okno Router, druhé `$second`, třetí `$third` a konec `$final`. Vrátí odpověď konce.
 *
 * @param  array<string, mixed>  $second
 * @param  array<string, mixed>  $third
 * @param  list<string>  $texts
 * @return TestResponse<Response>
 */
function settledDictation(mixed $test, array $second, array $third, array $texts, array $final = []): TestResponse
{
    FakeModel::swap([DictationReplies::router('appointment', CORRECTION_NOVAK), DictationReplies::appointment($second), DictationReplies::appointment($third), DictationReplies::appointment($final)]);
    $id = DictationApi::started($test, $test->token, $test->company);
    foreach ([1, 2, 3] as $seq) {
        DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice($texts, 0, $seq))->assertJsonPath('outcome', 'processed');
    }

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

/**
 * @param  TestResponse<Response>  $finished
 * @return array<string, mixed>|null
 */
function settledValue(TestResponse $finished, string $slot): ?array
{
    return collect($finished->json('slots'))->firstWhere('slot', $slot)['value'] ?? null;
}

it('faktura: „ne, tři“ nad řádky 3 a 5 se zeptá na druhý řádek, ten zůstane 5', function () {
    $number = fn (int $value) => ['kind' => 'number', 'value' => $value];
    FakeModel::swap([
        DictationReplies::router('invoice', CORRECTION_NOVAK),
        DictationReplies::invoice(['new_rows' => [
            ['tmp_id' => 't1', 'values' => [['field' => 'quantity', 'value' => $number(3)]]],
            ['tmp_id' => 't2', 'values' => [['field' => 'quantity', 'value' => $number(5)]]],
        ]]),
        DictationReplies::invoice([
            'changes' => [['slot' => RowSlot::key('r1', 'quantity'), 'value' => $number(3)], ['slot' => RowSlot::key('r2', 'quantity'), 'value' => $number(3)]],
            'corrections' => [correctionAt([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')], 0, 7)],
        ]),
        DictationReplies::invoice(),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    foreach ([1, 2, 3] as $seq) {
        DictationApi::window($this, $this->token, $this->company, $id, $seq, array_slice(['faktura Novák', 'tři a pět', 'ne, tři'], 0, $seq))->assertOk();
    }

    $finished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();

    expect(settledValue($finished, RowSlot::key('r2', 'quantity')))->toBe($number(5))
        ->and($finished->json('questions.0.question'))->toBe('Slyšela jsem „ne, tři“. Mám podle toho změnit množství na 2. řádku?')
        ->and($finished->json('questions.0.options'))->toBe([])
        ->and(storedCorrections($this->company)[0]['options'])->toEqual([['slot' => RowSlot::key('r2', 'quantity'), 'value' => $number(3), 'cleared' => false]]);
});

it('termín: zopakované k čemu a navržený čas se zeptá na čas, ten zůstane', function () {
    $earlier = [...CORRECTION_LATER_TIME, 'time' => '10:00'];

    $finished = settledDictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')], ['slot' => 'time', 'value' => $earlier]]], [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')], ['slot' => 'time', 'value' => CORRECTION_LATER_TIME]],
        'corrections' => [correctionAt(['about', 'time'], 0, 12)],
    ], ['termín u Nováka', 'lišty v deset', 'ne v patnáct']);

    expect(settledValue($finished, 'time'))->toEqual($earlier)
        ->and($finished->json('questions.0.question'))->toBe('Slyšela jsem „ne v patnáct“. Mám podle toho změnit kdy?')
        ->and(storedCorrections($this->company)[0]['options'])->toEqual([['slot' => 'time', 'value' => CORRECTION_LATER_TIME, 'cleared' => false]]);
});

it('návrh smazat prázdný konec a návrh k čemu se zeptá na k čemu, to zůstane', function () {
    $finished = settledDictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')]]], [
        'changes' => [['slot' => 'end', 'value' => ['kind' => 'clear']], ['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [correctionAt(['end', 'about'], 0, 10)],
    ], ['termín u Nováka', 'lišty', 'ne obklady']);

    expect(settledValue($finished, 'about'))->toBe(DictationReplies::about('lišty'))
        ->and($finished->json('questions.0.question'))->toBe('Slyšela jsem „ne obklady“. Mám podle toho změnit k čemu?')
        ->and(storedCorrections($this->company)[0]['slots'])->toBe(['about']);
});

it('novější hodnota návrh zruší, s opravou i bez ní', function (array $final) {
    $finished = settledDictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')]]], [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [correctionAt(['about', 'time'], 0, 10)],
    ], ['termín u Nováka', 'lišty', 'ne obklady'], $final);

    expect(settledValue($finished, 'about'))->toBe(DictationReplies::about('dlažba'))
        ->and($finished->json('questions'))->toBe([])
        ->and(storedCorrections($this->company))->toBe([]);
})->with([
    'změna s opravou v jiném úseku' => [['changes' => [['slot' => 'about', 'value' => DictationReplies::about('dlažba')]], 'corrections' => [correctionAt(['about'], 0, 2)]]],
    'změna bez opravy' => [['changes' => [['slot' => 'about', 'value' => DictationReplies::about('dlažba')]]]],
]);

it('dvě opravy různých slotů nad překrytým rozsahem dají dvě otázky a návrh první nezmizí', function () {
    $questions = correctionQuestions($this, [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [correctionAt(['who', 'about'], 0, 8), correctionAt(['time', 'end'], 5, 13)],
    ]);

    expect(array_column($questions, 'slots'))->toBe([['who', 'about'], ['time', 'end']])
        ->and($questions[0]['options'][1]['value'])->toBe(DictationReplies::about('obklady'));
});

it('dvě opravy různých slotů nad týmž prázdným rozsahem dají dvě otázky bez citace', function () {
    $questions = correctionQuestions($this, ['corrections' => [correctionAt(['who', 'about'], 5, 5), correctionAt(['time', 'end'], 5, 5)]]);

    expect(array_column($questions, 'slots'))->toBe([['who', 'about'], ['time', 'end']]);
});

it('opravy se stejnou trojicí se spárují podle trojice a slotů', function () {
    $third = ['corrections' => [correctionAt(['who', 'about'], 0, 2, 's9'), correctionAt(['time', 'end'], 0, 2)]];
    $questions = correctionQuestions($this, $third, ['corrections' => [correctionAt(['who', 'about'], 0, 2)]]);
    $stored = storedCorrections($this->company);

    expect(array_column($questions, 'correction'))->toBe([['segment_id' => 's3', 'from' => 0, 'to' => 2], ['segment_id' => 's3', 'from' => 0, 'to' => 2]])
        ->and(array_column($questions, 'slots'))->toBe(array_column($stored, 'slots'))
        ->and(array_column($stored, 'slots'))->toBe([['who', 'about'], ['time', 'end']]);
});
