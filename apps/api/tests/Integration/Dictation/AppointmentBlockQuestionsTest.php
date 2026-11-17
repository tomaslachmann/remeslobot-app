<?php

use App\Domain\Ai\FakeModel;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationCorrections;
use Tests\Support\Dictation\DictationReplies;

/*
 * Co hotovému bloku termínu chybí (#1147, rozhodnutí manažera k #269): druh termínu, konec práce
 * a konec před začátkem jsou otázky po domluvení, nic se nedomýšlí. Model je fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
});

/** @return array{kind: string, value: string} */
function gapKind(string $kind): array
{
    return ['kind' => 'appointment_kind', 'value' => $kind];
}

/** @return array<string, string> čas termínu (`time`), nebo jen den (`day`) */
function gapWhen(string $day, ?string $time = null): array
{
    return $time === null ? ['kind' => 'day', 'day' => $day] : ['kind' => 'time', 'day' => $day, 'time' => $time];
}

/**
 * Termín u Nováka se sloty `$values` (slot → hodnota) z druhého okna; vrátí odpověď konce.
 *
 * @param  array<string, array<string, mixed>>  $values
 * @return TestResponse<Response>
 */
function gapAppointment(object $test, array $values): TestResponse
{
    $changes = array_map(fn (string $slot, array $value) => ['slot' => $slot, 'value' => $value], array_keys($values), $values);
    FakeModel::swap([DictationReplies::router('appointment', DictationCorrections::NOVAK), DictationReplies::appointment(['changes' => $changes]), DictationReplies::appointment()]);
    $id = DictationApi::started($test, $test->token, $test->company);
    DictationApi::window($test, $test->token, $test->company, $id, 1, ['termín u Nováka'])->assertOk();
    DictationApi::window($test, $test->token, $test->company, $id, 2, ['termín u Nováka', 'desátého března'])->assertOk();

    return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
}

it('chybí druh termínu: otázka „Zaměření, nebo práce?“ s oběma druhy jako možnostmi', function () {
    $finished = gapAppointment($this, ['time' => gapWhen('2027-03-10', '08:00')]);

    expect($finished->json('questions'))->toEqual([[
        'slots' => ['kind'], 'question' => 'Zaměření, nebo práce?', 'options' => [gapKind('survey'), gapKind('work')], 'correction' => null,
    ]])->and($finished->json('proposal_ids'))->toBe([]);
});

it('práce bez konce se zeptá do kdy, zaměření bez konce ne', function (string $kind, array $questions) {
    $finished = gapAppointment($this, ['kind' => gapKind($kind), 'time' => gapWhen('2027-03-10', '08:00')]);

    expect(array_column($finished->json('questions'), 'question'))->toBe($questions)
        ->and(array_column($finished->json('questions'), 'slots'))->toBe($questions === [] ? [] : [['end']]);
})->with([
    'práce' => ['work', ['Do kdy to mám blokovat?']],
    'zaměření' => ['survey', []],
]);

it('konec před začátkem je otázka na konec, i u zaměření', function (string $kind, array $end) {
    $finished = gapAppointment($this, ['kind' => gapKind($kind), 'time' => gapWhen('2027-03-10', '13:00'), 'end' => $end]);

    expect($finished->json('questions'))->toEqual([['slots' => ['end'], 'question' => 'Konec mi vychází před začátkem. Do kdy to mám blokovat?', 'options' => [], 'correction' => null]]);
})->with([
    'týž den dřív' => ['work', gapWhen('2027-03-10', '10:00')],
    'dřívější den' => ['work', gapWhen('2027-03-09')],
    'zaměření' => ['survey', gapWhen('2027-03-10', '12:30')],
    'dřívější den s pozdějším časem' => ['work', gapWhen('2027-03-09', '16:00')],
]);

it('úplný termín otázky nemá; konec, který se před začátek nedá dát, není chyba', function (array $end) {
    $finished = gapAppointment($this, ['kind' => gapKind('work'), 'time' => gapWhen('2027-03-10', '13:00'), 'end' => $end]);

    expect($finished->json('questions'))->toBe([]);
})->with([
    'později týž den' => [gapWhen('2027-03-10', '16:00')],
    'týž den bez času' => [gapWhen('2027-03-10')],
    'další den' => [gapWhen('2027-03-11')],
    'další den s dřívějším časem' => [gapWhen('2027-03-11', '10:00')],
    'shodný čas začátku a konce' => [gapWhen('2027-03-10', '13:00')],
]);

it('začátek jen den, konec s časem týž den: konec se za „před“ nepočítá', function () {
    $finished = gapAppointment($this, ['kind' => gapKind('work'), 'time' => gapWhen('2027-03-10'), 'end' => gapWhen('2027-03-10', '10:00')]);

    expect($finished->json('questions'))->toBe([]);
});

it('chybí druh a konec je před začátkem: obě otázky, nejdřív druh, pak konec', function () {
    $finished = gapAppointment($this, ['time' => gapWhen('2027-03-10', '13:00'), 'end' => gapWhen('2027-03-10', '10:00')]);

    expect(array_column($finished->json('questions'), 'slots'))->toBe([['kind'], ['end']])
        ->and(array_column($finished->json('questions'), 'question'))->toBe(['Zaměření, nebo práce?', 'Konec mi vychází před začátkem. Do kdy to mám blokovat?']);
});

it('nejdřív nejasné sloty, pak otázky nad blokem', function () {
    $finished = gapAppointment($this, ['time' => gapWhen('2027-03-10', '03:00'), 'end' => gapWhen('2027-03-10', '16:00')]);

    expect(array_column($finished->json('questions'), 'slots'))->toBe([['time'], ['kind']]);
});

it('slot, na který se už ptá pravidlo, druhou otázku nedostane', function () {
    $finished = gapAppointment($this, ['kind' => gapKind('work'), 'time' => gapWhen('2027-03-10', '13:00'), 'end' => gapWhen('2027-03-10', '03:00')]);

    expect(array_column($finished->json('questions'), 'slots'))->toBe([['end']])
        ->and($finished->json('questions.0.question'))->toBe('Je to 3:00 v noci, nebo 15:00?');
});
