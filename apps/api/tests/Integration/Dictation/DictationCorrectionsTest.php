<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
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
        ->and($questions[0]['options'])->toEqual([['slot' => 'who', 'value' => CORRECTION_DVORAK], ['slot' => 'about', 'value' => null]])
        ->and(CompanyContext::run($this->company, fn () => json_decode((string) DB::table('dictations')->value('corrections'), true)))->toEqual([[
            'slots' => ['who', 'about'], 'segment_id' => 's3', 'from' => 4, 'to' => 13, 'quote' => 'u Dvořáka',
            'options' => [['slot' => 'who', 'value' => CORRECTION_DVORAK], ['slot' => 'about', 'value' => null]],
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
        ->toEqual(['slot' => 'about', 'value' => DictationReplies::about('obklady')]);
})->with([
    'víc slotů' => [['about', 'time'], 'Slyšela jsem „ne obklady“, ale nevím, čeho se to týká. Mám změnit k čemu, nebo kdy?', [['slot' => 'about', 'value' => DictationReplies::about('obklady')], ['slot' => 'time', 'value' => null]]],
    'jeden slot druhu věty' => [['about', 'quantity'], 'Slyšela jsem „ne obklady“. Mám podle toho změnit k čemu?', []],
]);
