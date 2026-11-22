<?php

use Tests\Support\Documents\GoldenTotals;

/*
 * Schválená tabulka testů #46 přes golden fixtures. Čísla jsou psaná ručně, ne vygenerovaná
 * z výpočtu. TODO(#487): fixtures zkontroluje účetní; odchylka má vlastní ticket a opravená
 * čísla schvaluje zakladatel.
 */

dataset('golden', fn () => array_map(fn (array $case) => [$case], GoldenTotals::all()));

it('spočítá golden fixture na haléř', function (array $case) {
    expect(GoldenTotals::compute($case['input'])->toArray())->toBe($case['expected']);
})->with('golden');

it('má případy schválené tabulky, změnu sazby z obou stran a rozdělení DPH na položky', function () {
    $cases = array_map(fn (array $case) => $case['case'], GoldenTotals::all());
    sort($cases);

    expect($cases)->toBe([
        'dobropis',
        'hotovost',
        'neplátce',
        'plátce, ceny bez DPH',
        'plátce, ceny s DPH',
        'plátce, ceny s DPH, víc položek a sleva',
        'plátce, víc položek v sazbě 21 % a 12 %',
        'změna sazby, DUZP po změně',
        'změna sazby, DUZP před změnou',
        '§ 92e',
    ]);
});

it('nemá ve fixtures desetinné číslo', function () {
    $cases = GoldenTotals::all();
    $floats = 0;
    array_walk_recursive($cases, function (mixed $value) use (&$floats) {
        $floats += is_float($value) ? 1 : 0;
    });

    expect($floats)->toBe(0);
});
