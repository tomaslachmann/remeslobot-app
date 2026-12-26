<?php

use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/*
 * Čas do věty pro zákazníka (#628): tak, jak ho řekne člověk, i s předložkou před dnem i hodinou.
 */

it('okamžik do věty má předložku podle dne', function (string $at, string $phrase) {
    expect(SpokenTime::on(CarbonImmutable::parse($at, 'Europe/Prague'), Timezone::fromName('Europe/Prague')))->toBe($phrase);
})->with([
    'pondělí' => ['2026-11-09 08:00', 'v pondělí 9. listopadu v 8:00'],
    'úterý' => ['2026-11-10 09:30', 'v úterý 10. listopadu v 9:30'],
    'středa' => ['2026-11-11 10:00', 've středu 11. listopadu v 10:00'],
    'čtvrtek' => ['2026-11-12 11:00', 've čtvrtek 12. listopadu v 11:00'],
    'pátek' => ['2026-11-13 15:00', 'v pátek 13. listopadu v 15:00'],
    'sobota' => ['2026-11-14 16:00', 'v sobotu 14. listopadu v 16:00'],
    'neděle' => ['2026-11-15 19:00', 'v neděli 15. listopadu v 19:00'],
]);

it('před hodinou se říká „ve“, kde to člověk řekne, ve větě i u dne s datem', function (int $hour, string $preposition) {
    $at = CarbonImmutable::parse('2026-11-11', 'Europe/Prague')->setTime($hour, 0);

    expect(SpokenTime::on($at, Timezone::fromName('Europe/Prague')))->toBe("ve středu 11. listopadu {$preposition} {$hour}:00")
        ->and(SpokenTime::of($at, Timezone::fromName('Europe/Prague')))->toBe("středa 11. 11. {$preposition} {$hour}:00");
})->with([
    [1, 'v'], [2, 've'], [3, 've'], [4, 've'], [5, 'v'], [11, 'v'],
    [12, 've'], [13, 've'], [14, 've'], [15, 'v'], [19, 'v'], [20, 've'], [21, 've'], [22, 've'], [23, 've'],
]);

it('víc časů téhož dne: den jen jednou, předložka u každé hodiny a „nebo“ před poslední', function (array $hours, string $phrase) {
    $times = array_map(fn (string $hour) => CarbonImmutable::parse("2026-11-16T{$hour}:00", 'Europe/Prague'), $hours);

    expect(SpokenTime::onSameDay($times, Timezone::fromName('Europe/Prague')))->toBe($phrase);
})->with([
    'jeden' => [['08:00'], 'v pondělí 16. listopadu v 8:00'],
    'dva' => [['08:00', '13:00'], 'v pondělí 16. listopadu v 8:00 nebo ve 13:00'],
    'tři' => [['08:00', '10:00', '13:00'], 'v pondělí 16. listopadu v 8:00, v 10:00 nebo ve 13:00'],
]);

it('okamžik je v pásmu firmy, ne v UTC', function () {
    expect(SpokenTime::on(CarbonImmutable::parse('2026-11-11T23:30:00Z'), Timezone::fromName('Asia/Tokyo')))->toBe('ve čtvrtek 12. listopadu v 8:30');
});

it('den do věty má předložku, měsíc slovem a nekončí tečkou', function () {
    expect(SpokenTime::onDay(LocalDate::fromString('2026-11-13')))->toBe('v pátek 13. listopadu')
        ->and(SpokenTime::onDay(LocalDate::fromString('2026-11-11')))->toBe('ve středu 11. listopadu');
});

it('okno s koncem o půlnoci řekne den podle začátku', function () {
    $during = new TimeRange(CarbonImmutable::parse('2026-11-11 22:00', 'Europe/Prague'), CarbonImmutable::parse('2026-11-12 00:00', 'Europe/Prague'));

    expect(SpokenTime::between($during, Timezone::fromName('Europe/Prague')))->toBe('ve středu 11. listopadu od 22:00 do 0:00');
});

it('okamžik s rokem je v pásmu firmy a rok nese z místního data', function (string $at, string $timezone, string $spoken) {
    expect(SpokenTime::withYear(new DateTimeImmutable($at), Timezone::fromName($timezone)))->toBe($spoken);
})->with([
    'odpoledne' => ['2026-11-09T13:05:00Z', 'Europe/Prague', 'pondělí 9. 11. 2026, 14:05'],
    'přes přelom roku' => ['2026-12-31T23:30:00Z', 'Europe/Prague', 'pátek 1. 1. 2027, 0:30'],
]);

it('okamžik s rokem bere i Carbon', function () {
    expect(SpokenTime::withYear(CarbonImmutable::parse('2026-07-15T06:30:00Z'), Timezone::fromName('Europe/Prague')))->toBe('středa 15. 7. 2026, 8:30');
});

it('okno z časů s posunem se řekne v jejich pásmu, bez pásma firmy (#1235)', function (string $start, string $end, string $spoken) {
    expect(SpokenTime::written(CarbonImmutable::createFromFormat(DATE_ATOM, $start), CarbonImmutable::createFromFormat(DATE_ATOM, $end)))->toBe($spoken);
})->with([
    'téhož dne' => ['2026-11-26T09:00:00+01:00', '2026-11-26T11:30:00+01:00', 'čtvrtek 26. 11. od 9:00 do 11:30'],
    'v létě' => ['2026-07-15T14:00:00+02:00', '2026-07-15T16:00:00+02:00', 'středa 15. 7. od 14:00 do 16:00'],
    'přes půlnoc' => ['2026-11-11T22:00:00+01:00', '2026-11-12T01:00:00+01:00', 'středa 11. 11. od 22:00 do čtvrtek 12. 11. 1:00'],
    'přes přechod na zimní čas' => ['2026-10-24T23:30:00+02:00', '2026-10-25T02:30:00+01:00', 'sobota 24. 10. od 23:30 do neděle 25. 10. 2:30'],
]);

it('v hovoru řekne den i hodinu slovy v pásmu firmy', function (string $iso, string $expected) {
    $at = CarbonImmutable::parse($iso);
    $phrase = SpokenTime::aloud($at, Timezone::fromName('Europe/Prague'));

    expect($phrase)->toBe($expected)->not->toMatch('/[0-9:]/');
})->with([
    ['2026-11-16T00:00:00Z', 'v pondělí šestnáctého listopadu v jednu hodinu'],
    ['2026-11-17T01:30:00Z', 'v úterý sedmnáctého listopadu ve dvě hodiny a třicet minut'],
    ['2026-11-18T07:37:00Z', 've středu osmnáctého listopadu v osm hodin a třicet sedm minut'],
    ['2026-11-19T13:00:00Z', 've čtvrtek devatenáctého listopadu ve čtrnáct hodin'],
    ['2026-11-20T08:01:00Z', 'v pátek dvacátého listopadu v devět hodin a jednu minutu'],
    ['2026-11-21T11:04:00Z', 'v sobotu dvacátého prvního listopadu ve dvanáct hodin a čtyři minuty'],
    ['2026-05-30T22:00:00Z', 'v neděli třicátého prvního května o půlnoci'],
]);

it('okno v hovoru skloňuje hodiny i minuty po od a do', function () {
    $window = new TimeRange(CarbonImmutable::parse('2026-11-19T08:30:00+01:00'), CarbonImmutable::parse('2026-11-19T14:00:00+01:00'));

    expect(SpokenTime::aloudBetween($window, Timezone::fromName('Europe/Prague')))
        ->toBe('ve čtvrtek devatenáctého listopadu od osmi hodin a třiceti minut do čtrnácti hodin');
});
