<?php

use App\Domain\Units\Money\MoneyInput;

/*
 * Částka ve vstupu nástroje (#2059): model ji posílá jako číslo v téže jednotce, jak ji čte („380 Kč“ = 380), kód ji
 * převede na haléře. Desetinná část jsou haléře, nic se nezaokrouhluje.
 */

it('číslo, jak částka zní, je nejmenší jednotka přesně', function (int|float $said, int $hellers) {
    expect(MoneyInput::minorUnits($said))->toBe($hellers);
})->with([
    'celé koruny' => [380, 38000],
    'koruny s haléři' => [1200.5, 120050],
    'dvě desetinná místa' => [1200.55, 120055],
    'nepřesný zápis desetinného čísla (0.29 * 100 = 28.999…)' => [0.29, 29],
    'nepřesný zápis dolů (19.99 * 100 = 1998.999…)' => [19.99, 1999],
    'celé číslo jako desetinné' => [380.0, 38000],
    'součet desetinných čísel (0.1 + 0.2 = 0.30000000000000004)' => [0.1 + 0.2, 30],
    'nula' => [0, 0],
    'velká částka přesně' => [12345678.9, 1234567890],
]);

it('co není částka v korunách s nejvýš dvěma desetinnými místy, nepřevede', function (mixed $said) {
    expect(MoneyInput::minorUnits($said))->toBeNull();
})->with([
    'tři desetinná místa' => [380.555],
    'tři desetinná místa s nepřesným zápisem (1.005 * 100 = 100.4999…)' => [1.005],
    'šum nad zápisem desetinného čísla' => [380.0000001],
    'záporná částka' => [-1],
    'záporná s haléři' => [-0.5],
    'půl haléře' => [0.005],
    'text' => ['380'],
    'null' => [null],
    'pravdivostní hodnota' => [true],
    'nekonečno' => [INF],
    'není číslo' => [NAN],
    'za mezí přesnosti' => [1.0e14],
    'těsně za mezí přesnosti (10 bilionů Kč a haléř)' => [10000000000000.01],
    'záporná za mezí přesnosti' => [-1.0e14],
]);

it('číslo pro model se převede zpátky na tytéž haléře, i u velkých částek (blok diktátu, #2081)', function (int $minor, int|float $number) {
    expect(MoneyInput::number($minor))->toBe($number)
        ->and(MoneyInput::minorUnits(MoneyInput::number($minor)))->toBe($minor);
})->with([
    'jeden haléř' => [1, 0.01],
    'koruny s haléři' => [38050, 380.5],
    'celé koruny' => [38000, 380],
    'pod 20 mil. Kč' => [1999999999, 19999999.99],
    'přes 100 mil. Kč' => [12345678901, 123456789.01],
    'přes 10 mld. Kč' => [1234567890123, 12345678901.23],
    'přes 1 bilion Kč' => [123456789012345, 1234567890123.45],
    'na mezi přesnosti (10 bilionů Kč)' => [1000000000000000, 10000000000000],
    // Tyhle haléře pevná odchylka 1e-6 neuznala (chyba zápisu double roste s velikostí čísla).
    'přes 269 mil. Kč' => [26944808610, 269448086.1],
    'přes 1 mld. Kč' => [121606219484, 1216062194.84],
    'přes 74 mld. Kč' => [7456078907032, 74560789070.32],
    'přes 330 mld. Kč' => [33041547961315, 330415479613.15],
    'přes 5 bilionů Kč' => [517171862478265, 5171718624782.65],
]);

it('pole s částkou má typ číslo a jednotku stejnou všude', function () {
    expect(MoneyInput::schema('Cena za jednotku.'))->toBe(['type' => 'number', 'description' => 'Cena za jednotku. '.MoneyInput::UNIT]);
    expect(MoneyInput::schema('Cena, jinak null.', nullable: true))->toBe(['type' => ['number', 'null'], 'description' => 'Cena, jinak null. '.MoneyInput::UNIT]);
});
