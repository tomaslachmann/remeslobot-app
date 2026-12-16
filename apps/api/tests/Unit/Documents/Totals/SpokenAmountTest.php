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

it('částka k úhradě ze součtů má větu o dani; když o dani nejde říct pravdivou větu, částka chybí (#2059)', function (array $totals, ?string $spoken) {
    expect(SpokenAmount::payable($totals, 'CZK'))->toBe($spoken);
})->with([
    'neplátce' => [['payable' => 120000, 'vat' => 0, 'recap' => [['vat_mode' => 'non_payer']]], '1 200 Kč'],
    'daň v částce' => [['payable' => 121000, 'vat' => 21000, 'recap' => [['vat_mode' => 'standard']]], '1 210 Kč s DPH'],
    'přenesená daňová povinnost' => [['payable' => 100000, 'vat' => 0, 'recap' => [['vat_mode' => 'reverse_charge_92e']]], '1 000 Kč bez DPH'],
    'smíšená daň' => [['payable' => 221000, 'vat' => 21000, 'recap' => [['vat_mode' => 'standard'], ['vat_mode' => 'reverse_charge_92e']]], null],
    'neznámý režim' => [['payable' => 120000, 'vat' => 0, 'recap' => [['vat_mode' => 'unknown_mode']]], null],
    'bez částky' => [['vat' => 0, 'recap' => []], null],
]);
