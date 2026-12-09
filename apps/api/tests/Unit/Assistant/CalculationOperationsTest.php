<?php

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\Calculate\Operations\Multiply\MultiplyOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Subtract\SubtractOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Sum\SumOperation;

/*
 * Druhy výpočtu kalkulačky `calculate` (#1890): počítá kód celočíselně v haléřích, násobek zaokrouhluje stejně
 * jako částka položky faktury (half-up od nuly, množství na tři desetinná místa).
 */

it('sečte dvě i víc částek', function (array $amounts, int $expected) {
    expect((new SumOperation)->calculate($amounts, null))->toBe($expected);
})->with([
    'dvě' => [[300000, 400000], 700000],
    'tři se zápornou' => [[100000, 250050, -50], 350000],
]);

it('odečte druhou částku od první', function () {
    expect((new SubtractOperation)->calculate([1000000, 250050], null))->toBe(749950)
        ->and((new SubtractOperation)->calculate([100, 250], null))->toBe(-150);
});

it('vynásobí cenu množstvím jako položka faktury, i s desetinným množstvím a půlhaléřem nahoru', function (int $price, string $quantity, int $expected) {
    expect((new MultiplyOperation)->calculate([$price], $quantity))->toBe($expected);
})->with([
    'celé množství' => [45000, '3', 135000],
    'desetinné' => [45000, '2.5', 112500],
    'půlhaléř nahoru' => [12345, '1.5', 18518],
    'záporné množství' => [12345, '-1.5', -18518],
    'tři desetinná místa' => [100, '0.333', 33],
]);

it('vstup, který k operaci nesedí, odmítne větou pro model', function (object $operation, array $amounts, ?string $quantity) {
    expect(fn () => $operation->calculate($amounts, $quantity))->toThrow(Rejection::class);
})->with([
    'součet jedné částky' => [new SumOperation, [100], null],
    'součet s množstvím' => [new SumOperation, [100, 200], '2'],
    'rozdíl tří částek' => [new SubtractOperation, [1, 2, 3], null],
    'rozdíl s množstvím' => [new SubtractOperation, [1, 2], '2'],
    'násobek bez množství' => [new MultiplyOperation, [100], null],
    'násobek dvou částek' => [new MultiplyOperation, [100, 200], '2'],
    'množství slovem' => [new MultiplyOperation, [100], 'dva'],
    'množství s čárkou' => [new MultiplyOperation, [100], '2,5'],
    'součet mimo bigint' => [new SumOperation, [PHP_INT_MAX, 1], null],
]);
