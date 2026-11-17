<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Crystallization\Rows\RowSlot;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationCorrections;
use Tests\Support\Dictation\DictationReplies;

/*
 * Životní cyklus otevřené opravy (#268, rozhodnutí manažera k PR #466): změna jmenovaného slotu do
 * bloku nejde, slot do vyřešení neztuhne, slot, který se změnil nebo už návrh drží, z opravy vypadne
 * a bez návrhu oprava zaniká. Řemeslníkova oprava se neztratí a zastaralý návrh nic nepřepíše.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
});

it('opravu, kterou finální průchod platně vyřešil, otázka nemá', function () {
    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'])]], [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who'])],
    ]);

    expect($questions)->toBe([]);
});

it('oprava jednoho slotu, kterou stabilizátor nepřijal (bez změny), otázku nevyřeší', function () {
    $questions = DictationCorrections::questions($this, ['corrections' => [DictationCorrections::at(['who', 'about'])]], ['corrections' => [DictationCorrections::at(['who'])]]);

    expect(array_column($questions, 'slots'))->toBe([['who', 'about']]);
});

it('změna kandidáta jmenovaného v nejasné opravě blok nezmění, hodnota zůstane jako návrh', function (array $slots, string $text, array $options) {
    FakeModel::swap([
        DictationReplies::router('appointment', null),
        DictationReplies::appointment(['changes' => [DictationCorrections::SURVEY, ['slot' => 'about', 'value' => DictationReplies::about('lišty')]]]),
        DictationReplies::appointment([
            'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
            'corrections' => [DictationCorrections::at($slots, 7, 17, 's2')],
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
        ->and(DictationCorrections::stored($this->company)[0]['options'][0])
        ->toEqual(['slot' => 'about', 'value' => DictationReplies::about('obklady'), 'cleared' => false]);
})->with([
    'víc slotů' => [['about', 'time'], 'Slyšela jsem „ne obklady“, ale nevím, čeho se to týká. Mám změnit k čemu, nebo kdy?', [['slot' => 'about', 'value' => DictationReplies::about('obklady'), 'cleared' => false], ['slot' => 'time', 'value' => null, 'cleared' => false]]],
    'jeden slot druhu věty' => [['about', 'quantity'], 'Slyšela jsem „ne obklady“. Mám podle toho změnit k čemu?', []],
]);

it('finální průchod vyřeší opravu nad týmž úsekem: slot do té doby neztuhl', function () {
    [$states, $finished] = DictationCorrections::windows($this, [
        DictationCorrections::ambiguous(),
        DictationReplies::appointment(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]], 'corrections' => [DictationCorrections::at(['who'], segment: 's2')]]),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(DictationCorrections::who($finished)['value'])->toBe(DictationCorrections::DVORAK)
        ->and(DictationCorrections::discards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and($finished->json('questions'))->toBe([]);
});

it('pozdější změna bez opravy slot změní; oprava bez návrhu zaniká a slot může ztuhnout', function () {
    [$states, $finished] = DictationCorrections::windows($this, [
        DictationCorrections::ambiguous(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]]]),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(DictationCorrections::who($finished)['value'])->toBe(DictationCorrections::DVORAK)
        ->and(DictationCorrections::who($finished)['state'])->toBe('frozen')
        ->and(DictationCorrections::discards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and($finished->json('questions'))->toBe([])
        ->and(DictationCorrections::stored($this->company))->toBe([]);
});

it('platná oprava v novém segmentu slot změní a znovu se neptá, ať návrh byl, nebo ne', function (bool $proposal) {
    [$states, $finished] = DictationCorrections::windows($this, [
        DictationCorrections::ambiguous($proposal),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]], 'corrections' => [DictationCorrections::at(['who'], 0, 9, 's3')]]),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(DictationCorrections::who($finished)['value'])->toBe(DictationCorrections::DVORAK)
        ->and(DictationCorrections::discards($this->company, 'who'))->toBe(['correction_multiple_slots'])
        ->and($finished->json('questions'))->toBe([]);
})->with([
    'stejný návrh' => [true],
    'bez návrhu' => [false],
]);

it('oprava otevřená i po konci slot drží: v hotovém bloku zůstane kandidátem a otázka se položí', function () {
    [$states, $finished] = DictationCorrections::windows($this, [DictationCorrections::ambiguous(), DictationReplies::appointment(), DictationReplies::appointment()]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate'])
        ->and(DictationCorrections::who($finished)['state'])->toBe('candidate')
        ->and(array_column($finished->json('questions'), 'slots'))->toBe([['who', 'about']]);
});

it('vyřešená oprava slot přestane držet a další okno ho nechá ztuhnout', function () {
    [$states] = DictationCorrections::windows($this, [
        DictationCorrections::ambiguous(),
        DictationReplies::appointment(['changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]], 'corrections' => [DictationCorrections::at(['who'], segment: 's2')]]),
        DictationReplies::appointment(),
        DictationReplies::appointment(),
    ]);

    expect($states)->toBe(['candidate', 'candidate', 'candidate', 'frozen']);
});

it('zadržení nezahodí platnou opravu ztuhlého slotu ve stejném průchodu', function () {
    $questions = DictationCorrections::questions($this, [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who']), DictationCorrections::at(['who', 'about'], 0, 2)],
    ]);
    $who = DictationCorrections::storedSlot($this->company, 'who');

    expect($who['value'])->toBe(DictationCorrections::DVORAK)
        ->and($who['previous_value'])->toBe(DictationCorrections::NOVAK)
        ->and($questions)->toBe([])
        ->and(DictationCorrections::stored($this->company))->toBe([]);
});

it('nový řádek u druhu věty bez řádků konec diktátu neshodí', function () {
    FakeModel::swap([
        DictationReplies::router('invoice', DictationCorrections::NOVAK),
        DictationReplies::invoice([
            'sentence_kind' => 'appointment',
            'new_rows' => [['tmp_id' => 't1', 'values' => [['field' => 'quantity', 'value' => ['kind' => 'number', 'value' => 2]]]]],
            'corrections' => [DictationCorrections::at(['who', RowSlot::newRowKey('t1', 'quantity')], 0, 2, 's2')],
        ]),
        DictationReplies::appointment(['sentence_kind' => 'invoice']),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['faktura Novák'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['faktura Novák', 'ne, dvakrát'])->assertOk();

    $finished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();

    expect(DictationCorrections::stored($this->company)[0]['slots'])->toBe(['who'])
        ->and(array_column($finished->json('questions'), 'question'))->toBe(['Slyšela jsem „ne“. Mám podle toho změnit komu?'])
        ->and(DictationCorrections::discards($this->company, RowSlot::newRowKey('t1', 'quantity')))->toContain('unknown_slot');
});

it('slot, který návrh už drží, vypadne i s klíči hodnoty v jiném pořadí, otázka zůstane na druhý', function () {
    [, $finished] = DictationCorrections::windows($this, [
        DictationReplies::appointment([
            'changes' => [DictationCorrections::SURVEY, ['slot' => 'who', 'value' => ['said' => 'Novák', 'kind' => 'new_person']], ['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
            'corrections' => [DictationCorrections::at(['who', 'about'], segment: 's2')],
        ]),
        DictationReplies::appointment(),
    ]);

    expect(array_column($finished->assertOk()->json('questions'), 'slots'))->toBe([['about']]);
});

it('finální průchod bez návrhu nepřepíše návrh z dřívějšího okna', function () {
    DictationCorrections::questions($this, [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who', 'about'])],
    ], ['corrections' => [DictationCorrections::at(['who', 'about'])]]);

    expect(DictationCorrections::stored($this->company)[0]['options'][0])->toEqual(['slot' => 'who', 'value' => DictationCorrections::DVORAK, 'cleared' => false]);
});

it('co zadržení zahodilo, zapíše do tahu a nenavrhne', function () {
    DictationCorrections::questions($this, [
        'changes' => [
            ['slot' => 'who', 'value' => DictationReplies::about('Dvořák')],
            ['slot' => 'about', 'value' => DictationReplies::about('koupelna')],
            ['slot' => 'about', 'value' => DictationReplies::about('kuchyň')],
        ],
        'corrections' => [DictationCorrections::at(['who', 'about'])],
    ]);

    expect(DictationCorrections::discards($this->company, 'who'))->toBe(['correction_multiple_slots', 'wrong_value_kind'])
        ->and(DictationCorrections::discards($this->company, 'about'))->toBe(['correction_multiple_slots', 'conflicting_entries'])
        ->and(array_column(DictationCorrections::stored($this->company)[0]['options'], 'value'))->toBe([null, null]);
});

it('návrh smazat slot má příznak, blok se nezmění', function () {
    $questions = DictationCorrections::questions($this, [
        'changes' => [['slot' => 'who', 'value' => ['kind' => 'clear']]],
        'corrections' => [DictationCorrections::at(['who', 'about'])],
    ]);

    expect($questions[0]['options'])->toEqual([['slot' => 'who', 'value' => null, 'cleared' => true], ['slot' => 'about', 'value' => null, 'cleared' => false]]);
    $who = DictationCorrections::storedSlot($this->company, 'who');
    expect($who['value'])->toBe(DictationCorrections::NOVAK);
});

it('faktura: „ne, tři“ nad řádky 3 a 5 se zeptá na druhý řádek, ten zůstane 5', function () {
    $number = fn (int $value) => ['kind' => 'number', 'value' => $value];
    FakeModel::swap([
        DictationReplies::router('invoice', DictationCorrections::NOVAK),
        DictationReplies::invoice(['new_rows' => [
            ['tmp_id' => 't1', 'values' => [['field' => 'quantity', 'value' => $number(3)]]],
            ['tmp_id' => 't2', 'values' => [['field' => 'quantity', 'value' => $number(5)]]],
        ]]),
        DictationReplies::invoice([
            'changes' => [['slot' => RowSlot::key('r1', 'quantity'), 'value' => $number(3)], ['slot' => RowSlot::key('r2', 'quantity'), 'value' => $number(3)]],
            'corrections' => [DictationCorrections::at([RowSlot::key('r1', 'quantity'), RowSlot::key('r2', 'quantity')], 0, 7)],
        ]),
        DictationReplies::invoice(),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    foreach ([1, 2, 3] as $seq) {
        DictationApi::window($this, $this->token, $this->company, $id, $seq, array_slice(['faktura Novák', 'tři a pět', 'ne, tři'], 0, $seq))->assertOk();
    }

    $finished = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();

    expect(DictationCorrections::value($finished, RowSlot::key('r2', 'quantity')))->toBe($number(5))
        ->and($finished->json('questions.0.question'))->toBe('Slyšela jsem „ne, tři“. Mám podle toho změnit množství na 2. řádku?')
        ->and($finished->json('questions.0.options'))->toBe([])
        ->and(DictationCorrections::stored($this->company)[0]['options'])->toEqual([['slot' => RowSlot::key('r2', 'quantity'), 'value' => $number(3), 'cleared' => false]]);
});

it('termín: zopakované k čemu a navržený čas se zeptá na čas, ten zůstane', function () {
    $earlier = [...DictationCorrections::LATER_TIME, 'time' => '10:00'];

    $finished = DictationCorrections::dictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')], ['slot' => 'time', 'value' => $earlier]]], [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')], ['slot' => 'time', 'value' => DictationCorrections::LATER_TIME]],
        'corrections' => [DictationCorrections::at(['about', 'time'], 0, 12)],
    ], ['termín u Nováka', 'lišty v deset', 'ne v patnáct']);

    expect(DictationCorrections::value($finished, 'time'))->toEqual($earlier)
        ->and($finished->json('questions.0.question'))->toBe('Slyšela jsem „ne v patnáct“. Mám podle toho změnit kdy?')
        ->and(DictationCorrections::stored($this->company)[0]['options'])->toEqual([['slot' => 'time', 'value' => DictationCorrections::LATER_TIME, 'cleared' => false]]);
});

it('návrh smazat prázdný konec a návrh k čemu se zeptá na k čemu, to zůstane', function () {
    $finished = DictationCorrections::dictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')]]], [
        'changes' => [['slot' => 'end', 'value' => ['kind' => 'clear']], ['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [DictationCorrections::at(['end', 'about'], 0, 10)],
    ], ['termín u Nováka', 'lišty', 'ne obklady']);

    expect(DictationCorrections::value($finished, 'about'))->toBe(DictationReplies::about('lišty'))
        ->and($finished->json('questions.0.question'))->toBe('Slyšela jsem „ne obklady“. Mám podle toho změnit k čemu?')
        ->and(DictationCorrections::stored($this->company)[0]['slots'])->toBe(['about']);
});

it('novější hodnota návrh zruší, s opravou i bez ní', function (array $final) {
    $finished = DictationCorrections::dictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')]]], [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [DictationCorrections::at(['about', 'time'], 0, 10)],
    ], ['termín u Nováka', 'lišty', 'ne obklady'], $final);

    expect(DictationCorrections::value($finished, 'about'))->toBe(DictationReplies::about('dlažba'))
        ->and($finished->json('questions'))->toBe([])
        ->and(DictationCorrections::stored($this->company))->toBe([]);
})->with([
    'změna s opravou v jiném úseku' => [['changes' => [['slot' => 'about', 'value' => DictationReplies::about('dlažba')]], 'corrections' => [DictationCorrections::at(['about'], 0, 2)]]],
    'změna bez opravy' => [['changes' => [['slot' => 'about', 'value' => DictationReplies::about('dlažba')]]]],
]);

it('platná oprava jednoho slotu nad týmž i jiným úsekem nechá návrh druhého slotu a zeptá se na něj', function (int $from, int $to) {
    $finished = DictationCorrections::dictation($this, ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('lišty')], ['slot' => 'time', 'value' => [...DictationCorrections::LATER_TIME, 'time' => '10:00']]]], [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')], ['slot' => 'time', 'value' => DictationCorrections::LATER_TIME]],
        'corrections' => [DictationCorrections::at(['about', 'time'], 0, 10)],
    ], ['termín u Nováka', 'lišty v deset', 'ne obklady v patnáct'], [
        'changes' => [['slot' => 'about', 'value' => DictationReplies::about('obklady')]],
        'corrections' => [DictationCorrections::at(['about'], $from, $to)],
    ]);

    expect(DictationCorrections::value($finished, 'about'))->toBe(DictationReplies::about('obklady'))
        ->and(array_column($finished->json('questions'), 'question'))->toBe(['Slyšela jsem „ne obklady“. Mám podle toho změnit kdy?'])
        ->and(DictationCorrections::stored($this->company)[0]['options'])->toEqual([['slot' => 'time', 'value' => DictationCorrections::LATER_TIME, 'cleared' => false]]);
})->with([
    'týž úsek' => [0, 10],
    'jiný úsek' => [11, 20],
]);

it('odmítnutá vlastní oprava jmenovaného slotu zůstane návrhem', function () {
    $questions = DictationCorrections::questions($this, [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who'], 4, 99), DictationCorrections::at(['who', 'about'], 0, 2)],
    ]);

    expect(DictationCorrections::storedSlot($this->company, 'who')['value'])->toBe(DictationCorrections::NOVAK)
        ->and(DictationCorrections::discards($this->company, 'who'))->toContain('range_outside_segment')
        ->and(array_column($questions, 'slots'))->toBe([['who', 'about']])
        ->and($questions[0]['options'][0])->toEqual(['slot' => 'who', 'value' => DictationCorrections::DVORAK, 'cleared' => false]);
});

it('návrh z odmítnuté vlastní opravy nezmizí, když se změní druhý jmenovaný slot', function () {
    $questions = DictationCorrections::questions($this, [
        'changes' => [['slot' => 'who', 'value' => DictationCorrections::DVORAK]],
        'corrections' => [DictationCorrections::at(['who'], 4, 99), DictationCorrections::at(['who', 'about'], 0, 2)],
    ], ['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]]]);

    expect(array_column($questions, 'question'))->toBe(['Slyšela jsem „ne“. Mám podle toho změnit komu?'])
        ->and(DictationCorrections::stored($this->company)[0]['options'])->toEqual([['slot' => 'who', 'value' => DictationCorrections::DVORAK, 'cleared' => false]]);
});
