<?php

use App\Domain\Documents\Totals\SpokenAmount;

it('částka je v tvaru pro řemeslníka: haléře jen když jsou, nic se nezaokrouhluje', function (int $amount, string $spoken) {
    expect(SpokenAmount::of($amount))->toBe($spoken);
})->with([
    'celé koruny' => [847000, '8 470 Kč'],
    'haléře' => [847050, '8 470,50 Kč'],
    'jeden haléř se nezaokrouhlí' => [847001, '8 470,01 Kč'],
    'miliony' => [123456789, '1 234 567,89 Kč'],
    'nula' => [0, '0 Kč'],
    'záporná (dobropis)' => [-65050, '-650,50 Kč'],
    'pod korunu záporná' => [-50, '-0,50 Kč'],
]);

it('jiná měna se za koruny nevydává', function () {
    expect(SpokenAmount::of(1250, 'EUR'))->toBe('12,50 EUR');
});
