<?php

use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use Tests\Support\FixedHolidays;
use Tests\Support\ForbiddenHolidays;

/**
 * Úseky dne jako dvojice ISO okamžiků v UTC. Hlídá i to, co musí platit vždy:
 * každý úsek je neprázdný a začíná nejdřív tam, kde skončil předchozí.
 *
 * @param  array<mixed>  $week
 * @return list<array{string, string}>
 */
function intervals(string $timezone, array $week, string $date): array
{
    $intervals = WorkingHours::fromArray(Timezone::fromName($timezone), $week)->on(LocalDate::fromString($date), new FixedHolidays);

    foreach ($intervals as $i => [$from, $to]) {
        expect($from->lessThan($to))->toBeTrue("Úsek {$i} je prázdný.");

        if ($i > 0) {
            expect($from->greaterThanOrEqualTo($intervals[$i - 1][1]))->toBeTrue("Úsek {$i} se překrývá s předchozím.");
        }
    }

    return array_map(fn (array $u) => [$u[0]->toIso8601String(), $u[1]->toIso8601String()], $intervals);
}

it('ve svátek pracovní doba neexistuje', function () {
    $workingHours = WorkingHours::default(Timezone::fromName('Europe/Prague'));

    expect($workingHours->on(LocalDate::fromString('2026-10-28'), new FixedHolidays('2026-10-28')))->toBe([])
        ->and($workingHours->on(LocalDate::fromString('2026-10-27'), new FixedHolidays('2026-10-28')))->toHaveCount(1);
});

it('celý úsek se převádí do UTC podle letního a zimního času', function () {
    $week = WorkingHours::default(Timezone::fromName('Europe/Prague'))->toArray();

    expect(intervals('Europe/Prague', $week, '2026-10-23'))->toBe([['2026-10-23T05:00:00+00:00', '2026-10-23T15:00:00+00:00']])
        ->and(intervals('Europe/Prague', $week, '2026-10-26'))->toBe([['2026-10-26T06:00:00+00:00', '2026-10-26T16:00:00+00:00']]);
});

it('víkend nemá ve výchozí pracovní době žádné úseky', function () {
    expect(WorkingHours::default(Timezone::fromName('Europe/Prague'))->on(LocalDate::fromString('2026-10-31'), new FixedHolidays))->toBe([]);
});

it('jarní mezera úsek jen zkrátí nebo vyřadí, nikdy neprodlouží ani nepřekryje', function (array $intervals, array $expected) {
    expect(intervals('Europe/Prague', [7 => $intervals], '2027-03-28'))->toBe($expected);
})->with([
    'úsek celý v mezeře vypadne' => [[['02:30', '03:00']], []],
    'konec v mezeře: 01:30 SEČ až přechod' => [[['01:30', '02:30']], [['2027-03-28T00:30:00+00:00', '2027-03-28T01:00:00+00:00']]],
    'začátek v mezeře: přechod až 05:00 SELČ' => [[['02:30', '05:00']], [['2027-03-28T01:00:00+00:00', '2027-03-28T03:00:00+00:00']]],
    'navazující úseky se nepřekryjí' => [[['01:00', '02:30'], ['03:00', '04:00']], [['2027-03-28T00:00:00+00:00', '2027-03-28T01:00:00+00:00'], ['2027-03-28T01:00:00+00:00', '2027-03-28T02:00:00+00:00']]],
    'mimo mezeru beze změny' => [[['01:00', '01:30'], ['04:00', '05:00']], [['2027-03-28T00:00:00+00:00', '2027-03-28T00:30:00+00:00'], ['2027-03-28T02:00:00+00:00', '2027-03-28T03:00:00+00:00']]],
]);

it('přechod o půlnoci: úsek v mezeře vypadne, navazující se nezdvojí', function (array $intervals, array $expected) {
    expect(intervals('America/Santiago', [7 => $intervals], '2026-09-06'))->toBe($expected);
})->with([
    'úsek celý v mezeře' => [[['00:00', '00:30']], []],
    'začátek v mezeře' => [[['00:30', '01:30']], [['2026-09-06T04:00:00+00:00', '2026-09-06T04:30:00+00:00']]],
    'mezera a navazující úsek' => [[['00:00', '00:30'], ['01:00', '01:30']], [['2026-09-06T04:00:00+00:00', '2026-09-06T04:30:00+00:00']]],
    '00:00–02:00 trvá 1 h' => [[['00:00', '02:00']], [['2026-09-06T04:00:00+00:00', '2026-09-06T05:00:00+00:00']]],
]);

it('dvojí hodina na konci dne: Santiago 2026-04-04 má 23:00–24:00 dvakrát', function (array $intervals, array $expected) {
    expect(intervals('America/Santiago', [6 => $intervals], '2026-04-04'))->toBe($expected);
})->with([
    '22:00–24:00 trvá 3 h' => [[['22:00', '24:00']], [['2026-04-05T01:00:00+00:00', '2026-04-05T04:00:00+00:00']]],
    '23:30–24:00 trvá 0,5 h' => [[['23:30', '24:00']], [['2026-04-05T02:30:00+00:00', '2026-04-05T03:00:00+00:00']]],
]);

it('posun o 30 minut: Lord Howe', function (string $date, array $intervals, array $expected) {
    expect(intervals('Australia/Lord_Howe', [7 => $intervals], $date))->toBe($expected);
})->with([
    'podzim, 01:00–01:45 trvá 1,25 h' => ['2026-04-05', [['01:00', '01:45']], [['2026-04-04T14:00:00+00:00', '2026-04-04T15:15:00+00:00']]],
    'podzim, 01:00–03:00 trvá 2,5 h' => ['2026-04-05', [['01:00', '03:00']], [['2026-04-04T14:00:00+00:00', '2026-04-04T16:30:00+00:00']]],
    'jaro, 02:00–02:30 v mezeře vypadne' => ['2026-10-04', [['02:00', '02:30']], []],
    'jaro, 01:00–03:00 trvá 1,5 h' => ['2026-10-04', [['01:00', '03:00']], [['2026-10-03T14:30:00+00:00', '2026-10-03T16:00:00+00:00']]],
]);

it('úsek přes podzimní dvojí hodinu trvá o hodinu déle', function (string $timezone, string $date, array $interval, array $expected) {
    $day = LocalDate::fromString($date)->dayOfWeek();

    expect(intervals($timezone, [$day => [$interval]], $date))->toBe([$expected]);
})->with([
    'Praha, začátek ve dvojí hodině: 02:00–06:00 trvá 5 h' => ['Europe/Prague', '2026-10-25', ['02:00', '06:00'], ['2026-10-25T00:00:00+00:00', '2026-10-25T05:00:00+00:00']],
    'Praha, konec ve dvojí hodině: 01:00–02:30 trvá 2,5 h' => ['Europe/Prague', '2026-10-25', ['01:00', '02:30'], ['2026-10-24T23:00:00+00:00', '2026-10-25T01:30:00+00:00']],
    'New York, konec ve dvojí hodině: 00:30–01:30 trvá 2 h' => ['America/New_York', '2026-11-01', ['00:30', '01:30'], ['2026-11-01T04:30:00+00:00', '2026-11-01T06:30:00+00:00']],
    'New York, začátek ve dvojí hodině: 01:30–03:00 trvá 2,5 h' => ['America/New_York', '2026-11-01', ['01:30', '03:00'], ['2026-11-01T05:30:00+00:00', '2026-11-01T08:00:00+00:00']],
]);

it('úsek, který do podzimní dvojí hodiny nezasahuje, se neprodlouží', function (string $timezone, string $date, array $intervals, array $expected) {
    $day = LocalDate::fromString($date)->dayOfWeek();

    expect(intervals($timezone, [$day => $intervals], $date))->toBe($expected);
})->with([
    'Praha 01:00–02:00 trvá 1 h' => ['Europe/Prague', '2026-10-25', [['01:00', '02:00']], [['2026-10-24T23:00:00+00:00', '2026-10-25T00:00:00+00:00']]],
    'Praha, navazující 01:30–02:00 a 02:00–02:30' => ['Europe/Prague', '2026-10-25', [['01:30', '02:00'], ['02:00', '02:30']], [['2026-10-24T23:30:00+00:00', '2026-10-25T00:00:00+00:00'], ['2026-10-25T00:00:00+00:00', '2026-10-25T00:30:00+00:00']]],
    'New York 00:00–01:00 trvá 1 h' => ['America/New_York', '2026-11-01', [['00:00', '01:00']], [['2026-11-01T04:00:00+00:00', '2026-11-01T05:00:00+00:00']]],
]);

it('úsek celý uvnitř podzimní dvojí hodiny se neprodlouží', function (string $timezone, string $date, array $intervals, array $expected) {
    $day = LocalDate::fromString($date)->dayOfWeek();

    expect(intervals($timezone, [$day => $intervals], $date))->toBe($expected);
})->with([
    'Praha 02:10–02:20 trvá 10 minut' => ['Europe/Prague', '2026-10-25', [['02:10', '02:20']], [['2026-10-25T00:10:00+00:00', '2026-10-25T00:20:00+00:00']]],
    'New York 01:00–01:45 trvá 45 minut' => ['America/New_York', '2026-11-01', [['01:00', '01:45']], [['2026-11-01T05:00:00+00:00', '2026-11-01T05:45:00+00:00']]],
    'Praha 02:00–03:00 trvá 1 h, končí s prvním výskytem' => ['Europe/Prague', '2026-10-25', [['02:00', '03:00']], [['2026-10-25T00:00:00+00:00', '2026-10-25T01:00:00+00:00']]],
    'Praha, dva úseky v prvním výskytu' => ['Europe/Prague', '2026-10-25', [['02:00', '02:20'], ['02:40', '02:50']], [['2026-10-25T00:00:00+00:00', '2026-10-25T00:20:00+00:00'], ['2026-10-25T00:40:00+00:00', '2026-10-25T00:50:00+00:00']]],
]);

it('úsek po konci předchozího ve dvojí hodině se s ním nepřekryje', function (array $intervals, array $expected) {
    expect(intervals('Europe/Prague', [7 => $intervals], '2026-10-25'))->toBe($expected);
})->with([
    'navazující úseky' => [[['00:00', '02:30'], ['02:30', '05:00']], [['2026-10-24T22:00:00+00:00', '2026-10-25T01:30:00+00:00'], ['2026-10-25T01:30:00+00:00', '2026-10-25T04:00:00+00:00']]],
    'druhý úsek celý ve druhém výskytu' => [[['00:00', '02:30'], ['02:40', '02:50']], [['2026-10-24T22:00:00+00:00', '2026-10-25T01:30:00+00:00'], ['2026-10-25T01:40:00+00:00', '2026-10-25T01:50:00+00:00']]],
    'přestávka ve dvojí hodině zůstane' => [[['00:00', '02:15'], ['02:45', '05:00']], [['2026-10-24T22:00:00+00:00', '2026-10-25T01:15:00+00:00'], ['2026-10-25T01:45:00+00:00', '2026-10-25T04:00:00+00:00']]],
]);

it('konec 24:00 je konec dne', function () {
    expect(intervals('Europe/Prague', [4 => [['18:00', '24:00']]], '2026-12-31'))->toBe([['2026-12-31T17:00:00+00:00', '2026-12-31T23:00:00+00:00']]);
});

it('den v týdnu bere z kalendáře: Pacific/Apia 2011-12-30 je pátek, ne sobota', function () {
    $workingHours = WorkingHours::fromArray(Timezone::fromName('Pacific/Apia'), [6 => [['07:00', '17:00']]]);

    expect($workingHours->on(LocalDate::fromString('2011-12-30'), new ForbiddenHolidays))->toBe([]);
});

it('den bez pracovní doby se na svátky neptá', function () {
    expect(WorkingHours::default(Timezone::fromName('Europe/Prague'))->on(LocalDate::fromString('2036-01-05'), new ForbiddenHolidays))->toBe([]);
});

it('toArray vrátí tvar pro fromArray, úseky seřazené', function () {
    $prague = Timezone::fromName('Europe/Prague');
    $workingHours = WorkingHours::fromArray($prague, [5 => [['13:00', '17:00'], ['07:00', '12:00']], 1 => [['07:00', '24:00']]]);

    expect($workingHours->toArray())->toBe([1 => [['07:00', '24:00']], 5 => [['07:00', '12:00'], ['13:00', '17:00']]])
        ->and(WorkingHours::fromArray($prague, $workingHours->toArray()))->toEqual($workingHours);
});

it('přijme týden z JSONu', function () {
    $week = json_decode('{"1": [["07:00", "17:00"]]}', true);

    expect(WorkingHours::fromArray(Timezone::fromName('Europe/Prague'), $week)->toArray())->toBe([1 => [['07:00', '17:00']]]);
});

it('odmítne nesmyslnou pracovní dobu', function (array $week) {
    WorkingHours::fromArray(Timezone::fromName('Europe/Prague'), $week);
})->throws(InvalidArgumentException::class)->with([
    'konec před začátkem' => [[1 => [['17:00', '07:00']]]],
    'neexistující minuta' => [[1 => [['07:75', '17:00']]]],
    'překryv úseků' => [[1 => [['11:00', '17:00'], ['07:00', '12:00']]]],
    'den 0' => [[0 => [['07:00', '17:00']]]],
    'den 8' => [[8 => [['07:00', '17:00']]]],
    'den jako text' => [['1a' => [['07:00', '17:00']]]],
    'koncový nový řádek' => [[1 => [['07:00', "17:00\n"]]]],
    'začátek 24:00' => [[1 => [['24:00', '24:00']]]],
    'konec za koncem dne' => [[1 => [['07:00', '24:30']]]],
    'úseky nejsou seznam' => [[1 => ['morning' => ['07:00', '12:00']]]],
    'úseky nejsou pole' => [[1 => '07:00–17:00']],
    'úsek s klíči from a to' => [[1 => [['from' => '07:00', 'to' => '17:00']]]],
    'úsek se třemi časy' => [[1 => [['07:00', '12:00', '17:00']]]],
    'čas jako číslo' => [[1 => [[7, 17]]]],
]);
