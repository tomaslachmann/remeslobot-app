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

it('před hodinou se říká „ve“, kde to člověk řekne', function (int $hour, string $preposition) {
    $at = CarbonImmutable::parse('2026-11-11', 'Europe/Prague')->setTime($hour, 0);

    expect(SpokenTime::on($at, Timezone::fromName('Europe/Prague')))->toBe("ve středu 11. listopadu {$preposition} {$hour}:00");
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

it('datum číslem nese rok, jen když není letošní', function (string $date, string $spoken) {
    expect(SpokenTime::numericDate(LocalDate::fromString($date), LocalDate::fromString('2026-11-10')))->toBe($spoken);
})->with([
    'letos' => ['2026-09-14', '14. 9.'],
    'letos na Nový rok' => ['2026-01-01', '1. 1.'],
    'loni' => ['2025-09-14', '14. 9. 2025'],
    'loni na Silvestra' => ['2025-12-31', '31. 12. 2025'],
    'příští rok' => ['2027-01-02', '2. 1. 2027'],
]);

it('okamžik s rokem je v pásmu firmy a rok nese z místního data', function (string $at, string $timezone, string $spoken) {
    expect(SpokenTime::withYear(new DateTimeImmutable($at), Timezone::fromName($timezone)))->toBe($spoken);
})->with([
    'odpoledne' => ['2026-11-09T13:05:00Z', 'Europe/Prague', 'pondělí 9. 11. 2026, 14:05'],
    'přes přelom roku' => ['2026-12-31T23:30:00Z', 'Europe/Prague', 'pátek 1. 1. 2027, 0:30'],
]);

it('okamžik s rokem bere i Carbon', function () {
    expect(SpokenTime::withYear(CarbonImmutable::parse('2026-07-15T06:30:00Z'), Timezone::fromName('Europe/Prague')))->toBe('středa 15. 7. 2026, 8:30');
});
