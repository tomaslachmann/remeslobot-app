<?php

use App\Domain\Units\Money\MoneyInput;

/*
 * Částka ve vstupu nástroje (#2059): model ji posílá jako číslo v téže jednotce, jak ji čte („380 Kč“ = 380), kód ji
 * převede na haléře. Desetinná část jsou haléře, nic se nezaokrouhluje.
 */

it('číslo, jak částka zní, jsou haléře přesně', function (int|float $said, int $hellers) {
    expect(MoneyInput::hellers($said))->toBe($hellers);
})->with([
    'celé koruny' => [380, 38000],
    'koruny s haléři' => [1200.5, 120050],
    'dvě desetinná místa' => [1200.55, 120055],
    'nepřesný zápis desetinného čísla (0.29 * 100 = 28.999…)' => [0.29, 29],
    'nepřesný zápis dolů (19.99 * 100 = 1998.999…)' => [19.99, 1999],
    'celé číslo jako desetinné' => [380.0, 38000],
    'záporná částka zůstane záporná (ověří ji akce)' => [-1, -100],
    'nula' => [0, 0],
    'velká částka přesně' => [12345678.9, 1234567890],
]);

it('co není částka v korunách s nejvýš dvěma desetinnými místy, nepřevede', function (mixed $said) {
    expect(MoneyInput::hellers($said))->toBeNull();
})->with([
    'tři desetinná místa' => [380.555],
    'půl haléře' => [0.005],
    'text' => ['380'],
    'null' => [null],
    'pravdivostní hodnota' => [true],
    'nekonečno' => [INF],
    'není číslo' => [NAN],
    'za mezí přesnosti' => [1.0e14],
    'záporná za mezí přesnosti' => [-1.0e14],
]);

it('pole s částkou má typ číslo a jednotku stejnou všude', function () {
    expect(MoneyInput::schema('Cena za jednotku.'))->toBe(['type' => 'number', 'description' => 'Cena za jednotku. '.MoneyInput::UNIT]);
});
