<?php

use App\Domain\Units\Quantity\Quantity;

/*
 * Množství jako text (#758): tečka pro výpočet, čárka pro člověka, ořez nul na jednom místě.
 */

it('pro výpočet je množství s tečkou, bez tisíců a bez nul na konci', function (int|float $value, string $decimal) {
    expect((new Quantity($value))->decimal())->toBe($decimal);
})->with([
    'celé' => [12, '12'],
    'kulaté číslo si nuly nechá' => [100, '100'],
    'desetinné' => [4.5, '4.5'],
    'nad tisíc' => [1000.5, '1000.5'],
    'tisícina' => [0.001, '0.001'],
    'zaokrouhlí na tři místa' => [1.23456, '1.235'],
    'nula' => [0, '0'],
]);

it('pro člověka je množství s čárkou a mezerou mezi tisíci', function (int|float $value, string $spoken) {
    expect((new Quantity($value))->spoken())->toBe($spoken);
})->with([
    'celé' => [12, '12'],
    'desetinné' => [4.5, '4,5'],
    'tisíce' => [1000, '1 000'],
    'tisíce desetinné' => [1000.5, '1 000,5'],
    'záporné' => [-0.5, '-0,5'],
    'nula' => [0, '0'],
]);

it('množství ze sloupce numeric(12,3) jde z desetinného řetězce, jiný text je chyba', function () {
    expect(Quantity::fromDecimal('12.500')->spoken())->toBe('12,5')
        ->and(Quantity::fromDecimal('1000.000')->spoken())->toBe('1 000')
        ->and(fn () => Quantity::fromDecimal('dvanáct'))->toThrow(InvalidArgumentException::class);
});
