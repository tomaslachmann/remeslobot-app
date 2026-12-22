<?php

use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;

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

it('množství ze sloupce numeric(12,3) jde z desetinného řetězce', function (string $decimal, string $spoken) {
    expect(Quantity::fromDecimal($decimal)->spoken())->toBe($spoken);
})->with([
    'desetinné' => ['12.500', '12,5'],
    'tisíce' => ['1000.000', '1 000'],
    'záporné (dobropis)' => ['-2.500', '-2,5'],
    'nejmenší krok' => ['0.001', '0,001'],
    'horní mez numeric(12,3)' => ['999999999.999', '999 999 999,999'],
    'dolní mez numeric(12,3)' => ['-999999999.999', '-999 999 999,999'],
]);

it('s jednotkou je množství a za mezerou její označení, bez jednotky jen číslo (#292)', function (?Unit $unit, string $written) {
    expect((new Quantity(1000.5))->withUnit($unit))->toBe($written);
})->with([
    'metr čtvereční' => [Unit::SquareMetre, '1 000,5 m²'],
    'hodina' => [Unit::Hour, '1 000,5 h'],
    'bez jednotky' => [null, '1 000,5'],
]);

it('množství z jiného textu než čísla je chyba', function () {
    expect(fn () => Quantity::fromDecimal('dvanáct'))->toThrow(InvalidArgumentException::class, 'Množství není číslo.');
});
