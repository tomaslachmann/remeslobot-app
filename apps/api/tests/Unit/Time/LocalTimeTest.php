<?php

use App\Support\Time\LocalTime;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

it('den firmy odpovídá místnímu času i přes změnu času', function (string $utc, string $den) {
    expect(LocalTime::localDate(CarbonImmutable::parse($utc, 'UTC'), 'Europe/Prague'))->toBe($den);
})->with([
    'sobota před změnou, 23:30 letního času' => ['2026-10-24 21:30', '2026-10-24'],
    'neděle změny, 23:30 zimního času' => ['2026-10-25 22:30', '2026-10-25'],
    'neděle změny, 0:30 po půlnoci letního času' => ['2026-10-24 22:30', '2026-10-25'],
    'jarní změna, 23:30 letního času' => ['2027-03-28 21:30', '2027-03-28'],
    'silvestr 23:59 místně' => ['2026-12-31 22:59', '2026-12-31'],
]);

it('ve státní svátek pracovní doba neexistuje', function () {
    $doba = WorkingHours::default('Europe/Prague');

    expect($doba->on('2026-10-28'))->toBe([])
        ->and($doba->on('2026-04-03'))->toBe([])
        ->and($doba->on('2026-10-27'))->toHaveCount(1);
});

it('pracovní doba se převádí do UTC podle letního a zimního času', function () {
    $doba = WorkingHours::default('Europe/Prague');

    [[$letoOd]] = $doba->on('2026-10-23');
    [[$zimaOd]] = $doba->on('2026-10-26');

    expect($letoOd->toIso8601String())->toBe('2026-10-23T05:00:00+00:00')
        ->and($zimaOd->toIso8601String())->toBe('2026-10-26T06:00:00+00:00');
});

it('víkend nemá ve výchozí pracovní době žádné úseky', function () {
    expect(WorkingHours::default('Europe/Prague')->on('2026-10-31'))->toBe([]);
});

it('odmítne nesmyslný úsek pracovní doby', function () {
    new WorkingHours('Europe/Prague', [1 => [['17:00', '07:00']]]);
})->throws(InvalidArgumentException::class);
