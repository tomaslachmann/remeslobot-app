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

it('blízký okamžik řekne jako tlačítko: ráno, zítra, dnem v týdnu, od týdne datem', function (string $now, string $at, bool $night, string $phrase) {
    $prague = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'Europe/Prague')->utc();

    expect(SpokenTime::soon($prague($at), $prague($now), Timezone::fromName('Europe/Prague'), $night))->toBe($phrase);
})->with([
    'večer na zítřek' => ['2026-11-10 19:30', '2026-11-11 08:00', false, 'zítra v 8:00'],
    'v noci na ráno' => ['2026-11-10 23:00', '2026-11-11 08:00', true, 'ráno v 8:00'],
    'po půlnoci téhož dne' => ['2026-11-11 00:30', '2026-11-11 08:00', true, 'ráno v 8:00'],
    'v noci na zítřejší odpoledne' => ['2026-11-10 23:00', '2026-11-11 14:00', true, 'zítra ve 14:00'],
    'dopoledne na dnešní odpoledne' => ['2026-11-11 10:00', '2026-11-11 14:00', false, 'dnes ve 14:00'],
    'v pátek v noci na pondělí' => ['2026-11-13 23:00', '2026-11-16 08:00', true, 'v pondělí v 8:00'],
    'v neděli v noci na pondělí' => ['2026-11-15 23:00', '2026-11-16 08:00', true, 'ráno v 8:00'],
    'šest dní' => ['2026-11-10 10:00', '2026-11-16 08:00', false, 'v pondělí v 8:00'],
    'týden' => ['2026-11-10 10:00', '2026-11-17 08:00', false, 'v úterý 17. listopadu v 8:00'],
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
    $phrase = SpokenTime::aloud(CarbonImmutable::parse($iso), Timezone::fromName('Europe/Prague'));

    expect($phrase)->toBe($expected)->not->toMatch('/[0-9:]/');
})->with([
    'den je v pásmu firmy, ne v UTC' => ['2026-11-15T23:01:00Z', 'v pondělí šestnáctého listopadu jednu minutu po půlnoci'],
    'půl hodiny' => ['2026-11-17T01:30:00Z', 'v úterý sedmnáctého listopadu ve dvě hodiny a třicet minut'],
    'celá hodina' => ['2026-11-19T13:00:00Z', 've čtvrtek devatenáctého listopadu ve čtrnáct hodin'],
    'letní čas' => ['2026-05-30T20:32:00Z', 'v sobotu třicátého května ve dvacet dvě hodiny a třicet dvě minuty'],
    'půl hodiny po půlnoci' => ['2026-05-30T22:30:00Z', 'v neděli třicátého prvního května třicet minut po půlnoci'],
    'půlnoc je začátek dne' => ['2026-05-30T22:00:00Z', 'v neděli třicátého prvního května hned po půlnoci'],
]);

it('v hovoru má každá hodina správný tvar po v/ve i po od a do', function (int $hour, string $at, string $from) {
    $prague = Timezone::fromName('Europe/Prague');
    $start = CarbonImmutable::parse(sprintf('2026-11-19T%02d:00:00+01:00', $hour));

    expect(SpokenTime::aloud($start, $prague))->toBe("ve čtvrtek devatenáctého listopadu {$at}")
        ->and(SpokenTime::aloudBetween(new TimeRange($start, $start->addDay()->startOfDay()), $prague))->toBe("ve čtvrtek devatenáctého listopadu od {$from} do půlnoci")
        ->and(SpokenTime::aloudBetween(new TimeRange($start->startOfDay(), $start), $prague))->toBe("ve čtvrtek devatenáctého listopadu od půlnoci do {$from}");
})->with([
    [1, 'v jednu hodinu', 'jedné hodiny'],
    [2, 've dvě hodiny', 'dvou hodin'],
    [3, 've tři hodiny', 'tří hodin'],
    [4, 've čtyři hodiny', 'čtyř hodin'],
    [5, 'v pět hodin', 'pěti hodin'],
    [6, 'v šest hodin', 'šesti hodin'],
    [7, 'v sedm hodin', 'sedmi hodin'],
    [8, 'v osm hodin', 'osmi hodin'],
    [9, 'v devět hodin', 'devíti hodin'],
    [10, 'v deset hodin', 'deseti hodin'],
    [11, 'v jedenáct hodin', 'jedenácti hodin'],
    [12, 've dvanáct hodin', 'dvanácti hodin'],
    [13, 've třináct hodin', 'třinácti hodin'],
    [14, 've čtrnáct hodin', 'čtrnácti hodin'],
    [15, 'v patnáct hodin', 'patnácti hodin'],
    [16, 'v šestnáct hodin', 'šestnácti hodin'],
    [17, 'v sedmnáct hodin', 'sedmnácti hodin'],
    [18, 'v osmnáct hodin', 'osmnácti hodin'],
    [19, 'v devatenáct hodin', 'devatenácti hodin'],
    [20, 've dvacet hodin', 'dvaceti hodin'],
    [21, 've dvacet jedna hodin', 'dvaceti jedné hodiny'],
    [22, 've dvacet dvě hodiny', 'dvaceti dvou hodin'],
    [23, 've dvacet tři hodiny', 'dvaceti tří hodin'],
]);

it('v hovoru má minuta správný tvar po v/ve i po od a do', function (int $minute, string $at, string $from) {
    $prague = Timezone::fromName('Europe/Prague');
    $start = CarbonImmutable::parse(sprintf('2026-11-19T08:%02d:00+01:00', $minute));

    expect(SpokenTime::aloud($start, $prague))->toBe("ve čtvrtek devatenáctého listopadu v osm hodin a {$at}")
        ->and(SpokenTime::aloudBetween(new TimeRange($start, $start->addHour()), $prague))
        ->toBe("ve čtvrtek devatenáctého listopadu od osmi hodin a {$from} do devíti hodin a {$from}");
})->with([
    [1, 'jednu minutu', 'jedné minuty'],
    [2, 'dvě minuty', 'dvou minut'],
    [4, 'čtyři minuty', 'čtyř minut'],
    [5, 'pět minut', 'pěti minut'],
    [11, 'jedenáct minut', 'jedenácti minut'],
    [12, 'dvanáct minut', 'dvanácti minut'],
    [14, 'čtrnáct minut', 'čtrnácti minut'],
    [20, 'dvacet minut', 'dvaceti minut'],
    [21, 'dvacet jedna minut', 'dvaceti jedné minuty'],
    [23, 'dvacet tři minuty', 'dvaceti tří minut'],
    [30, 'třicet minut', 'třiceti minut'],
    [32, 'třicet dvě minuty', 'třiceti dvou minut'],
    [37, 'třicet sedm minut', 'třiceti sedmi minut'],
    [41, 'čtyřicet jedna minut', 'čtyřiceti jedné minuty'],
    [45, 'čtyřicet pět minut', 'čtyřiceti pěti minut'],
    [54, 'padesát čtyři minuty', 'padesáti čtyř minut'],
]);

it('okno v hovoru řekne den konce, jen když sahá do dalšího dne', function (string $start, string $end, string $expected) {
    $window = new TimeRange(CarbonImmutable::parse($start), CarbonImmutable::parse($end));

    expect(SpokenTime::aloudBetween($window, Timezone::fromName('Europe/Prague')))->toBe($expected);
})->with([
    'týž den' => ['2026-11-10T08:30:00+01:00', '2026-11-10T14:00:00+01:00', 'v úterý desátého listopadu od osmi hodin a třiceti minut do čtrnácti hodin'],
    'do půlnoci' => ['2026-11-10T22:00:00+01:00', '2026-11-11T00:00:00+01:00', 'v úterý desátého listopadu od dvaceti dvou hodin do půlnoci'],
    'celý den' => ['2026-11-10T00:00:00+01:00', '2026-11-11T00:00:00+01:00', 'v úterý desátého listopadu od půlnoci do půlnoci'],
    'kousek přes půlnoc' => ['2026-11-10T22:00:00+01:00', '2026-11-11T00:30:00+01:00', 'v úterý desátého listopadu od dvaceti dvou hodin do třiceti minut po půlnoci ve středu jedenáctého listopadu'],
    'přes půlnoc' => ['2026-11-10T22:00:00+01:00', '2026-11-11T01:21:00+01:00', 'v úterý desátého listopadu od dvaceti dvou hodin do jedné hodiny a dvaceti jedné minuty ve středu jedenáctého listopadu'],
    'do půlnoci dalšího dne' => ['2026-11-10T22:00:00+01:00', '2026-11-12T00:00:00+01:00', 'v úterý desátého listopadu od dvaceti dvou hodin do půlnoci ve středu jedenáctého listopadu'],
]);

it('den v hovoru je slovy, v každém měsíci ve 2. pádě', function (string $date, string $expected) {
    expect(SpokenTime::aloudDay(LocalDate::fromString($date)))->toBe($expected);
})->with([
    ['2026-01-01', 've čtvrtek prvního ledna'],
    ['2026-02-02', 'v pondělí druhého února'],
    ['2026-03-03', 'v úterý třetího března'],
    ['2026-04-11', 'v sobotu jedenáctého dubna'],
    ['2026-05-10', 'v neděli desátého května'],
    ['2026-06-19', 'v pátek devatenáctého června'],
    ['2026-07-20', 'v pondělí dvacátého července'],
    ['2026-08-21', 'v pátek dvacátého prvního srpna'],
    ['2026-09-22', 'v úterý dvacátého druhého září'],
    ['2026-10-29', 've čtvrtek dvacátého devátého října'],
    ['2026-11-11', 've středu jedenáctého listopadu'],
    ['2026-12-31', 've čtvrtek třicátého prvního prosince'],
]);

it('žádná minuta dne ani den roku nemá v hovoru číslici ani dvojtečku', function () {
    $prague = Timezone::fromName('Europe/Prague');
    $midnight = CarbonImmutable::parse('2028-01-01T00:00:00+01:00');
    $phrases = [];
    foreach (range(0, 1439) as $minute) {
        $at = $midnight->addMinutes($minute);
        array_push($phrases, SpokenTime::aloud($at, $prague), SpokenTime::aloudBetween(new TimeRange($at, $at->addMinutes(61)), $prague));
    }
    foreach (range(0, 365) as $day) {
        $phrases[] = SpokenTime::aloudDay(LocalDate::fromString('2028-01-01')->plusDays($day));
    }

    expect(preg_grep('/[0-9:]|\s{2}|^\s|\s$/u', $phrases))->toBe([]);
});
