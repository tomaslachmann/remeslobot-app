<?php

use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;
use Tests\Support\FixedHolidays;

it('den firmy odpovídá místnímu času i přes změnu času', function (string $utc, string $day) {
    expect((string) Timezone::fromName('Europe/Prague')->localDate(CarbonImmutable::parse($utc, 'UTC')))->toBe($day);
})->with([
    'sobota před změnou, 23:30 letního času' => ['2026-10-24 21:30', '2026-10-24'],
    'neděle změny, 23:30 zimního času' => ['2026-10-25 22:30', '2026-10-25'],
    'neděle změny, 0:30 po půlnoci letního času' => ['2026-10-24 22:30', '2026-10-25'],
    'jarní změna, 23:30 letního času' => ['2027-03-28 21:30', '2027-03-28'],
    'silvestr 23:59 místně' => ['2026-12-31 22:59', '2026-12-31'],
]);

it('převede zpětně kompatibilní název na kanonický', function (string $name, string $canonical) {
    expect(Timezone::fromName($name)->name)->toBe($canonical);
})->with([
    ['Europe/Kiev', 'Europe/Kyiv'],
    ['US/Eastern', 'America/New_York'],
    ['Asia/Calcutta', 'Asia/Kolkata'],
    ['Europe/Prague', 'Europe/Prague'],
]);

it('aliasy UTC převede na UTC', function (string $name) {
    expect(Timezone::fromName($name)->name)->toBe('UTC');
})->with(['UTC', 'Etc/UTC', 'Etc/GMT', 'Etc/GMT+0', 'GMT', 'GMT0', 'Zulu']);

it('každé kanonické pásmo PHP zůstane samo sebou', function () {
    $changed = [];

    foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL) as $name) {
        if (Timezone::fromName($name)->name !== $name) {
            $changed[] = $name;
        }
    }

    expect($changed)->toBe([]);
});

it('odmítne vše kromě IANA názvu', function (string $name) {
    Timezone::fromName($name);
})->throws(InvalidArgumentException::class)->with([
    'zkratka' => 'CEST',
    'zkratka ze seznamu pásem' => 'CET',
    'americká zkratka ze seznamu pásem' => 'EST',
    'zkratka s letním časem' => 'EST5EDT',
    'zastaralý název bez oblasti' => 'Poland',
    'pevný offset' => '+02:00',
    'obrácené znaménko' => 'Etc/GMT+1',
    'obrácené znaménko na východ' => 'Etc/GMT-2',
    'překlep' => 'Europe/Praha',
    'malá písmena' => 'europe/prague',
    'prázdný' => '',
]);

it('uložený název přečte beze změny, i když by ho zápis převedl na kanonický', function (string $name) {
    expect(Timezone::fromStored($name)->name)->toBe($name);
})->with([
    'zpětně kompatibilní název' => 'Europe/Kiev',
    'název, který databáze pásem v PHP už nezná' => 'Canada/East-Saskatchewan',
    'kanonický název' => 'Europe/Prague',
]);

it('uložený zpětně kompatibilní název počítá podle kanonického pásma', function (string $name, string $date, string $instant) {
    $day = Timezone::fromStored($name)->day(LocalDate::fromString($date));

    expect($day->occurrences(LocalTime::fromString('07:00'))[0]->toIso8601String())->toBe($instant);
})->with([
    'databáze pásem v PHP název nezná' => ['Canada/East-Saskatchewan', '2026-07-01', '2026-07-01T13:00:00+00:00'],
    'Kyjev v letním čase' => ['Europe/Kiev', '2026-07-01', '2026-07-01T04:00:00+00:00'],
]);

it('uložená zkratka, pevný posun nebo překlep jsou poškozená data', function (string $name) {
    Timezone::fromStored($name);
})->throws(UnexpectedValueException::class)->with([
    'zkratka ze seznamu pásem' => 'CET',
    'americká zkratka' => 'EST',
    'pevný posun' => '+02:00',
    'obrácené znaménko' => 'Etc/GMT+1',
    'překlep' => 'Europe/Praha',
]);

it('z každého pásma, které čtení přijme, jde spočítat den i pracovní dobu', function () {
    $candidates = array_unique([
        ...DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),
        ...array_keys(DateTimeZone::listAbbreviations()),
        ...array_map(strtoupper(...), array_keys(DateTimeZone::listAbbreviations())),
        ...iterator_to_array(IntlTimeZone::createEnumeration() ?: []),
        '+02:00', '-05:30', 'GMT+1', 'UTC+01:00',
    ]);
    $monday = LocalDate::fromString('2026-10-26');
    $accepted = 0;

    foreach ($candidates as $name) {
        try {
            $timezone = Timezone::fromStored((string) $name);
        } catch (UnexpectedValueException) {
            continue;
        }

        $accepted++;
        $timezone->localDate(CarbonImmutable::parse('2026-07-01 12:00', 'UTC'));
        expect(WorkingHours::default($timezone)->on($monday, new FixedHolidays))->toHaveCount(1, $name);
    }

    expect($accepted)->toBeGreaterThan(400);
});

it('převede místní čas na okamžik v UTC', function (string $timezone, string $date, string $time, string $instant) {
    [$first, $last] = Timezone::fromName($timezone)->day(LocalDate::fromString($date))->occurrences(LocalTime::fromString($time));

    expect($first->toIso8601String())->toBe($instant)
        ->and($last->toIso8601String())->toBe($instant);
})->with([
    'letní čas' => ['Europe/Prague', '2026-07-01', '07:00', '2026-07-01T05:00:00+00:00'],
    'zimní čas' => ['Europe/Prague', '2026-12-01', '07:00', '2026-12-01T06:00:00+00:00'],
    '24:00 je konec dne' => ['Europe/Prague', '2026-12-31', '24:00', '2026-12-31T23:00:00+00:00'],
    'jarní mezera: přichytí se k přechodu' => ['Europe/Prague', '2027-03-28', '02:30', '2027-03-28T01:00:00+00:00'],
    'mezera o půlnoci' => ['America/Santiago', '2026-09-06', '00:30', '2026-09-06T04:00:00+00:00'],
    'Winamac 2007: dvouhodinová mezera při přechodu z CST na EDT' => ['America/Indiana/Winamac', '2007-03-11', '02:30', '2007-03-11T08:00:00+00:00'],
    'den, který v pásmu nenastal' => ['Pacific/Apia', '2011-12-30', '12:00', '2011-12-30T10:00:00+00:00'],
]);

it('v podzimní dvojí hodině vrátí oba výskyty', function (string $timezone, string $date, string $time, string $first, string $last) {
    $occurrences = Timezone::fromName($timezone)->day(LocalDate::fromString($date))->occurrences(LocalTime::fromString($time));

    expect(array_map(fn (CarbonImmutable $instant) => $instant->toIso8601String(), $occurrences))->toBe([$first, $last]);
})->with([
    'Praha opakuje 02:00–03:00' => ['Europe/Prague', '2026-10-25', '02:30', '2026-10-25T00:30:00+00:00', '2026-10-25T01:30:00+00:00'],
    'Praha, začátek dvojí hodiny' => ['Europe/Prague', '2026-10-25', '02:00', '2026-10-25T00:00:00+00:00', '2026-10-25T01:00:00+00:00'],
    'Praha, 03:00 už jen jednou' => ['Europe/Prague', '2026-10-25', '03:00', '2026-10-25T02:00:00+00:00', '2026-10-25T02:00:00+00:00'],
    'New York opakuje 01:00–02:00' => ['America/New_York', '2026-11-01', '01:30', '2026-11-01T05:30:00+00:00', '2026-11-01T06:30:00+00:00'],
]);

it('vylučující konec navazuje na poslední minutu před ním', function (string $timezone, string $date, string $time, string $first, string $last) {
    $ends = Timezone::fromName($timezone)->day(LocalDate::fromString($date))->endOccurrences(LocalTime::fromString($time));

    expect(array_map(fn (CarbonImmutable $instant) => $instant->toIso8601String(), $ends))->toBe([$first, $last]);
})->with([
    'Praha, konec v 02:00 do dvojí hodiny nezasahuje' => ['Europe/Prague', '2026-10-25', '02:00', '2026-10-25T00:00:00+00:00', '2026-10-25T00:00:00+00:00'],
    'Praha, konec ve dvojí hodině' => ['Europe/Prague', '2026-10-25', '02:30', '2026-10-25T00:30:00+00:00', '2026-10-25T01:30:00+00:00'],
    'Praha, konec v 03:00 uzavře kterýkoli výskyt' => ['Europe/Prague', '2026-10-25', '03:00', '2026-10-25T01:00:00+00:00', '2026-10-25T02:00:00+00:00'],
    'Praha, jarní mezera: konec v 03:00 je přechod' => ['Europe/Prague', '2027-03-28', '03:00', '2027-03-28T01:00:00+00:00', '2027-03-28T01:00:00+00:00'],
    'Praha, jarní mezera: konec v 02:00 je přechod' => ['Europe/Prague', '2027-03-28', '02:00', '2027-03-28T01:00:00+00:00', '2027-03-28T01:00:00+00:00'],
    'mimo změnu stejné jako místní čas' => ['Europe/Prague', '2026-07-01', '17:00', '2026-07-01T15:00:00+00:00', '2026-07-01T15:00:00+00:00'],
]);

it('rozsah převede na první a poslední místní den, vylučující konec o půlnoci do dne nepatří', function (string $start, string $end, string $first, string $last) {
    $days = Timezone::fromName('Europe/Prague')->localDays(new TimeRange(CarbonImmutable::parse($start, 'UTC'), CarbonImmutable::parse($end, 'UTC')));

    expect(array_map(fn (LocalDate $day) => (string) $day, $days))->toBe([$first, $last]);
})->with([
    'celý den, konec o místní půlnoci' => ['2026-11-09 23:00', '2026-11-10 23:00', '2026-11-10', '2026-11-10'],
    'minuta za půlnocí už je další den' => ['2026-11-09 23:00', '2026-11-10 23:01', '2026-11-10', '2026-11-11'],
    'tři dny' => ['2026-11-09 23:00', '2026-11-12 23:00', '2026-11-10', '2026-11-12'],
]);
