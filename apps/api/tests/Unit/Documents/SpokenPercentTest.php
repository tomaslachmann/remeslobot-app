<?php

use App\Domain\Documents\Totals\SpokenPercent;

it('basis pointy jako procenta s čárkou, desetinná místa jen když jsou', function (int $basisPoints, string $spoken) {
    expect(SpokenPercent::of($basisPoints))->toBe($spoken);
})->with([
    'základní sazba' => [2100, '21 %'],
    'půl procenta' => [1250, '12,5 %'],
    'setiny' => [1205, '12,05 %'],
    'kulatá desítka' => [1000, '10 %'],
    'nejmenší setiny' => [5, '0,05 %'],
    'nula' => [0, '0 %'],
]);
