<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationCorrections;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Persona\FixedPersonas;

/*
 * Otázka na opravu, která jmenuje víc slotů (#268, rozhodnutí manažera k PR #466): cituje řečený
 * úsek, jako možnosti nabídne jmenované sloty s navrženou hodnotou a páruje se podle úseku a slotů.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
});

it('dvě různé opravy v jednom okně dají dvě otázky s citací úseku a jmény slotů', function () {
    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'], 0, 2), DictationCorrections::at(['who', 'time', 'about'])]]);

    expect(array_column($questions, 'question'))->toBe([
        'Slyšela jsem „ne“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?',
        'Slyšela jsem „u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, kdy, nebo k čemu?',
    ])->and(array_column($questions, 'slots'))->toBe([['who', 'about'], ['who', 'time', 'about']]);
});

it('otázka nabídne jmenované sloty s hodnotou, kterou model navrhl, a návrh se uloží u diktátu', function () {
    $questions = DictationCorrections::questions($this, [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who', 'about'])],
    ]);

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['options'])->toEqual([['slot' => 'who', 'value' => DictationCorrections::DVORAK, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]])
        ->and(DictationCorrections::stored($this->company))->toEqual([[
            'slots' => ['who', 'about'], 'segment_id' => 's3', 'from' => 4, 'to' => 13, 'quote' => 'u Dvořáka',
            'options' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]],
        ]]);
});

it('stejná oprava v okně i ve finálním průchodu dá jednu otázku', function () {
    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'])]], ['corrections' => [DictationCorrections::at(['who', 'about'], 4, 12)]]);

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['question'])->toBe('Slyšela jsem „u Dvořák“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?');
});

it('oprava s rozsahem mimo segment se zeptá bez citace, řemeslník o ni nepřijde', function () {
    expect(array_column(DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'], 4, 99)]]), 'question'))
        ->toBe(['Slyšela jsem opravu, ale nevím, čeho se týká. Mám změnit komu, nebo k čemu?']);
});

it('sloveso otázky na opravu je v rodu persony parťáka', function () {
    FixedPersonas::use(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));

    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'])]]);

    expect(array_column($questions, 'question'))->toBe(['Slyšel jsem „u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?']);
});

it('oprava s neplatným segmentem se sloučí s pozdější platnou se stejnými sloty', function () {
    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'], segment: 's9')]], ['corrections' => [DictationCorrections::at(['who', 'about'])]]);

    expect(array_column($questions, 'question'))->toBe(['Slyšela jsem „u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?'])
        ->and($questions[0]['correction'])->toBe(['segment_id' => 's3', 'from' => 4, 'to' => 13]);
});

it('dvě opravy různých slotů nad překrytým rozsahem dají dvě otázky a návrh první nezmizí', function () {
    $questions = DictationCorrections::questions($this, [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [DictationCorrections::at(['who', 'about'], 0, 8), DictationCorrections::at(['time', 'end'], 5, 13)],
    ]);

    expect(array_column($questions, 'slots'))->toBe([['who', 'about'], ['time', 'end']])
        ->and($questions[0]['options'][1]['value'])->toBe(DictationReplies::about('obklady'));
});

it('dvě opravy různých slotů nad týmž prázdným rozsahem dají dvě otázky bez citace', function () {
    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'], 5, 5), DictationCorrections::at(['time', 'end'], 5, 5)]]);

    expect(array_column($questions, 'slots'))->toBe([['who', 'about'], ['time', 'end']]);
});

it('opravy se stejnou trojicí se spárují podle trojice a slotů', function () {
    $third = ['corrections' => [DictationCorrections::at(['who', 'about'], 0, 2, 's9'), DictationCorrections::at(['time', 'end'], 0, 2)]];
    $questions = DictationCorrections::questions($this, $third, ['corrections' => [DictationCorrections::at(['who', 'about'], 0, 2)]]);
    $stored = DictationCorrections::stored($this->company);

    expect(array_column($questions, 'correction'))->toBe([['segment_id' => 's3', 'from' => 0, 'to' => 2], ['segment_id' => 's3', 'from' => 0, 'to' => 2]])
        ->and(array_column($questions, 'slots'))->toBe(array_column($stored, 'slots'))
        ->and(array_column($stored, 'slots'))->toBe([['who', 'about'], ['time', 'end']]);
});

/**
 * Faktura: Router s `who` a v druhém okně odpověď `$second`; pak konec. Vrátí odpověď konce.
 *
 * @param  array<string, mixed>  $second
 * @return TestResponse<Response>
 */
function invoiceWithCorrections(mixed $test, array $second, string $text): TestResponse
{
    FakeModel::swap([DictationReplies::router('invoice', DictationCorrections::NOVAK), DictationReplies::invoice($second), DictationReplies::invoice()]);
    $id = DictationApi::started($test, $test->token, $test->company);
    DictationApi::window($test, $test->token, $test->company, $id, 1, ['faktura Novák'])->assertOk();
    DictationApi::window($test, $test->token, $test->company, $id, 2, ['faktura Novák', $text])->assertOk();

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

it('dvě opravy, ze kterých je stejná otázka, se zeptají jednou a obě zůstanou u diktátu', function (array $corrections, string $question, array $reference) {
    $finished = invoiceWithCorrections($this, ['corrections' => $corrections], 'ne, ne');

    expect(array_column($finished->json('questions'), 'question'))->toBe([$question])
        ->and($finished->json('questions.0.correction'))->toBe($reference)
        ->and(array_column(DictationCorrections::stored($this->company), 'slots'))->toBe([['who', 'about'], ['who', 'time']]);
})->with([
    'bez citace' => [
        [DictationCorrections::at(['who', 'about'], 0, 2, 's8'), DictationCorrections::at(['who', 'time'], 0, 2, 's9')],
        'Slyšela jsem opravu. Mám podle ní změnit komu?',
        ['segment_id' => 's8', 'from' => 0, 'to' => 2],
    ],
    'stejná citace' => [
        [DictationCorrections::at(['who', 'about'], 0, 2, 's2'), DictationCorrections::at(['who', 'time'], 4, 6, 's2')],
        'Slyšela jsem „ne“. Mám podle toho změnit komu?',
        ['segment_id' => 's2', 'from' => 0, 'to' => 2],
    ],
]);

it('otázka slotu a otázka opravy na tentýž slot jsou dvě otázky', function () {
    $finished = invoiceWithCorrections($this, [
        'questions' => [['slot' => 'who', 'question' => 'Novák, nebo Dvořák?', 'options' => []]],
        'corrections' => [DictationCorrections::at(['who', 'about'], 0, 2, 's2')],
    ], 'ne, ne');

    expect(array_column($finished->json('questions'), 'question'))->toBe(['Novák, nebo Dvořák?', 'Slyšela jsem „ne“. Mám podle toho změnit komu?'])
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who'], ['who']]);
});
