<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;

/*
 * Hrany výpočtu nad rámec schválené tabulky; čísla tabulky jsou v golden fixtures.
 */

/** @param list<LineItem> $lines */
function totals(array $lines, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless, string $date = '2026-11-05'): ComputedTotals
{
    return DocumentTotals::compute($lines, $basis, LocalDate::fromString($date), $payment, new VatRateSchedule([
        ['code' => 'standard', 'rate_bp' => 2100, 'valid_from' => '2013-01-01', 'valid_until' => null],
        ['code' => 'reduced', 'rate_bp' => 1500, 'valid_from' => '2013-01-01', 'valid_until' => '2024-01-01'],
        ['code' => 'reduced', 'rate_bp' => 1200, 'valid_from' => '2024-01-01', 'valid_until' => null],
    ]));
}

function untaxed(string $quantity, int $unitPrice): LineItem
{
    return new LineItem($quantity, $unitPrice, 'non_payer');
}

function standard(string $quantity, int $unitPrice, string $code = 'standard'): LineItem
{
    return new LineItem($quantity, $unitPrice, 'standard', $code);
}

it('zaokrouhlí položku half-up od nuly i pro záporné částky', function (string $quantity, int $amount) {
    expect(totals([untaxed($quantity, 1)])->lines[0]['amount'])->toBe($amount);
})->with([
    'polovina nahoru' => ['0.500', 1],
    'polovina záporně od nuly' => ['-0.500', -1],
    'pod polovinou' => ['0.499', 0],
    'pod polovinou záporně' => ['-0.499', 0],
    'nad polovinou záporně' => ['-1.500', -2],
]);

it('zaokrouhlí DPH half-up od nuly i pro záporné částky, zdola i shora', function (string $basis, string $quantity, int $unitPrice, int $vat) {
    expect(totals([standard($quantity, $unitPrice)], $basis)->vat)->toBe($vat);
})->with([
    // 50 hal × 21 % = 10,5
    'zdola kladně' => ['net', '1.000', 50, 11],
    'zdola záporně' => ['net', '-1.000', 50, -11],
    // 605 hal × 21 / 121 = 105 přesně
    'shora přesně' => ['gross', '5.000', 121, 105],
    // 3 hal × 21 / 121 = 0,52…
    'shora kladně' => ['gross', '1.000', 3, 1],
    'shora záporně' => ['gross', '-1.000', 3, -1],
]);

it('shora základ a DPH dají přesně součet položek', function (int $unitPrice) {
    $totals = totals([standard('1.000', $unitPrice)], 'gross');

    expect($totals->base + $totals->vat)->toBe($unitPrice)->and($totals->total)->toBe($unitPrice);
})->with([1, 2, 3, 99, 121, 800000, 1513043, -1, -3, -800000]);

it('počítá DPH ze součtu v rekapitulaci, ne po položkách', function () {
    // Po položkách: 12 hal × 21 % = 2,52 → 3, třikrát 9. Ze součtu: 36 × 21 % = 7,56 → 8.
    $totals = totals([standard('1.000', 12), standard('1.000', 12), standard('1.000', 12)]);

    expect($totals->vat)->toBe(8)->and($totals->base)->toBe(36)->and($totals->total)->toBe(44)
        ->and(array_column($totals->lines, 'amount'))->toBe([12, 12, 12]);
});

it('rozdělí rekapitulaci po sazbách a režimech v pořadí položek', function () {
    $totals = totals([
        standard('1.000', 10000),
        new LineItem('1.000', 20000, 'reverse_charge_92e'),
        standard('1.000', 10000, 'reduced'),
        standard('1.000', 30000),
    ]);

    expect(array_map(fn ($row) => $row->toArray(), $totals->recap))->toBe([
        ['vat_mode' => 'standard', 'vat_code' => 'standard', 'vat_rate_bp' => 2100, 'base' => 40000, 'vat' => 8400, 'total' => 48400],
        ['vat_mode' => 'reverse_charge_92e', 'vat_code' => null, 'vat_rate_bp' => 0, 'base' => 20000, 'vat' => 0, 'total' => 20000],
        ['vat_mode' => 'standard', 'vat_code' => 'reduced', 'vat_rate_bp' => 1200, 'base' => 10000, 'vat' => 1200, 'total' => 11200],
    ])->and($totals->base)->toBe(70000)
        ->and($totals->vat)->toBe(9600)
        ->and($totals->total)->toBe(79600);
});

it('dva kódy se stejnou sazbou dají dva řádky rekapitulace', function () {
    $totals = DocumentTotals::compute(
        [standard('1.000', 10000, 'first'), standard('1.000', 20000, 'second')],
        'net',
        LocalDate::fromString('2026-11-05'),
        PaymentMethod::Cashless,
        new VatRateSchedule([
            ['code' => 'first', 'rate_bp' => 2100, 'valid_from' => '2013-01-01', 'valid_until' => null],
            ['code' => 'second', 'rate_bp' => 2100, 'valid_from' => '2013-01-01', 'valid_until' => null],
        ]),
    );

    expect(array_map(fn ($row) => $row->toArray(), $totals->recap))->toBe([
        ['vat_mode' => 'standard', 'vat_code' => 'first', 'vat_rate_bp' => 2100, 'base' => 10000, 'vat' => 2100, 'total' => 12100],
        ['vat_mode' => 'standard', 'vat_code' => 'second', 'vat_rate_bp' => 2100, 'base' => 20000, 'vat' => 4200, 'total' => 24200],
    ]);
});

it('přenesená daňová povinnost a osvobozené plnění na jednom dokladu nesplynou', function () {
    $totals = totals([new LineItem('1.000', 10000, 'reverse_charge_92e'), new LineItem('1.000', 20000, 'exempt')]);

    expect(array_map(fn ($row) => $row->toArray(), $totals->recap))->toBe([
        ['vat_mode' => 'reverse_charge_92e', 'vat_code' => null, 'vat_rate_bp' => 0, 'base' => 10000, 'vat' => 0, 'total' => 10000],
        ['vat_mode' => 'exempt', 'vat_code' => null, 'vat_rate_bp' => 0, 'base' => 20000, 'vat' => 0, 'total' => 20000],
    ])->and($totals->total)->toBe(30000);
});

it('text režimu dá na doklad jednou, i když má režim víc položek', function () {
    $totals = totals([new LineItem('1.000', 100, 'reverse_charge_92e'), new LineItem('2.000', 100, 'reverse_charge_92e')]);

    expect($totals->notices)->toHaveCount(1)
        ->and($totals->notices[0])->toContain('Daň odvede zákazník')->toContain('§ 92e');
});

it('osvobozené plnění je bez DPH a text zatím nemá', function () {
    $totals = totals([new LineItem('1.000', 100, 'exempt')]);

    expect($totals->vat)->toBe(0)->and($totals->total)->toBe(100)->and($totals->notices)->toBe([]);
});

it('zaokrouhlí hotovost na koruny half-up od nuly a nechá základ a DPH', function (int $total, int $rounding, int $payable) {
    $totals = totals([untaxed('1.000', $total)], payment: PaymentMethod::Cash);

    expect($totals->cashRounding)->toBe($rounding)->and($totals->payable)->toBe($payable)
        ->and($totals->total)->toBe($total)->and($totals->base)->toBe($total);
})->with([
    'dolů' => [1513040, -40, 1513000],
    'polovina nahoru' => [1513050, 50, 1513100],
    'celé koruny' => [1513000, 0, 1513000],
    'záporně k nule' => [-1513040, 40, -1513000],
    'záporně polovina od nuly' => [-1513050, -50, -1513100],
]);

it('u plátce zaokrouhlení hotovosti nemění základ ani DPH', function () {
    // 100,10 Kč + 21 % = 21,02 (21,021 → 2102 hal), celkem 121,12 → k úhradě 121.
    $totals = totals([standard('1.000', 10010)], payment: PaymentMethod::Cash);

    expect($totals->base)->toBe(10010)->and($totals->vat)->toBe(2102)->and($totals->total)->toBe(12112)
        ->and($totals->cashRounding)->toBe(-12)->and($totals->payable)->toBe(12100);
});

it('bez hotovosti nezaokrouhluje', function () {
    $totals = totals([untaxed('1.000', 1513040)]);

    expect($totals->cashRounding)->toBe(0)->and($totals->payable)->toBe(1513040);
});

it('vybírá sazbu podle dne plnění včetně hranice změny', function (string $date, int $rateBp) {
    expect(totals([standard('1.000', 100, 'reduced')], date: $date)->lines[0]['vat_rate_bp'])->toBe($rateBp);
})->with([
    'poslední den staré sazby' => ['2023-12-31', 1500],
    'první den nové sazby' => ['2024-01-01', 1200],
    'dlouho po změně' => ['2026-11-05', 1200],
]);

it('odmítne den, pro který sazba neplatí, a neznámý kód', function (string $code, string $date) {
    expect(fn () => totals([standard('1.000', 100, $code)], date: $date))->toThrow(Rejection::class, 'neplatí');
})->with([
    'před platností' => ['standard', '2012-12-31'],
    'neznámý kód' => ['super', '2026-11-05'],
]);

it('hlídá vztah režimu a kódu sazby', function () {
    expect(fn () => totals([new LineItem('1.000', 100, 'standard')]))->toThrow(InvalidArgumentException::class, 'potřebuje kód sazby')
        ->and(fn () => totals([new LineItem('1.000', 100, 'non_payer', 'standard')]))->toThrow(InvalidArgumentException::class, 'nemá sazbu');
});

it('neznámý režim DPH je chyba, ne tichá nula', function () {
    expect(fn () => totals([new LineItem('1.000', 100, 'zero')]))->toThrow(LogicException::class, 'zero');
});

it('odmítne množství mimo tvar numeric(12,3)', function (string $quantity) {
    expect(fn () => new LineItem($quantity, 100, 'non_payer'))->toThrow(InvalidArgumentException::class, 'numeric(12,3)');
})->with(['1.2345', '1234567890', '1e3', '', '1,5', ' 1', "1.000\n"]);

it('počítá přesně i nad přesností desetinného čísla', function () {
    // 2^53 + 1 v desetinném čísle neexistuje, zaokrouhlilo by se na 2^53.
    $amount = 9007199254740993;

    expect(totals([untaxed('1.000', $amount)])->total)->toBe($amount)
        ->and(totals([standard('1.000', $amount)])->vat)->toBe(1891511843495609);
});

it('částku mimo bigint odmítne s kódem, nepřelije ji do desetinného čísla', function (LineItem $line) {
    try {
        totals([$line]);
        $this->fail('Částka měla být odmítnutá.');
    } catch (Rejection $rejection) {
        expect($rejection->reasonCode)->toBe('amount_out_of_range');
    }
})->with([
    'položka' => fn () => untaxed('2.000', PHP_INT_MAX),
    'záporná položka' => fn () => untaxed('-2.000', PHP_INT_MAX),
]);

it('přesně hranice bigint projde', function (int $amount) {
    $totals = totals([untaxed('1.000', $amount)]);

    expect($totals->lines[0]['amount'])->toBe($amount)
        ->and($totals->total)->toBe($amount)
        ->and($totals->payable)->toBe($amount);
})->with([
    'největší' => [PHP_INT_MAX],
    'nejmenší' => [PHP_INT_MIN],
]);

it('součet položek mimo bigint odmítne', function () {
    expect(fn () => totals([untaxed('1.000', PHP_INT_MAX), untaxed('1.000', 1)]))->toThrow(Rejection::class);
});

it('cenu s DPH u přenesené daňové povinnosti odmítne s kódem, než cokoli spočítá', function () {
    // Bez odmítnutí by 20 × 400 Kč s DPH potichu dalo základ 8 000,00 a DPH 0.
    try {
        totals([new LineItem('20.000', 40000, 'reverse_charge_92e')], 'gross');
        $this->fail('Kombinace měla být odmítnutá.');
    } catch (Rejection $rejection) {
        expect($rejection->reasonCode)->toBe('gross_prices_not_allowed')
            ->and($rejection->data)->toBe(['vat_mode' => 'reverse_charge_92e']);
    }
});

it('odmítne cenu s DPH, i když je režim až na další položce', function () {
    expect(fn () => totals([standard('1.000', 100), new LineItem('1.000', 100, 'reverse_charge_92e')], 'gross'))
        ->toThrow(Rejection::class);
});

it('přenesená daňová povinnost s cenou bez DPH dál projde', function () {
    expect(totals([new LineItem('20.000', 35000, 'reverse_charge_92e')], 'net')->total)->toBe(700000);
});

it('neplátce a osvobozené plnění s cenou s DPH nedají DPH a celkem je součet položek', function (string $mode) {
    $totals = totals([new LineItem('20.000', 40000, $mode)], 'gross');

    expect($totals->base)->toBe(800000)->and($totals->vat)->toBe(0)->and($totals->total)->toBe(800000);
})->with(['non_payer', 'exempt']);

it('neznámý základ ceny je chyba, ne tichý výpočet', function () {
    expect(fn () => totals([], 'brutto'))->toThrow(LogicException::class, 'brutto');
});

it('prázdný doklad je nula', function () {
    $totals = totals([]);

    expect($totals->toArray())->toBe(['lines' => [], 'recap' => [], 'base' => 0, 'vat' => 0, 'total' => 0, 'cash_rounding' => 0, 'payable' => 0, 'notices' => []]);
});

it('rozdělí DPH skupiny na položky tak, že součet dá přesně rekapitulaci', function () {
    // Po položkách 12 hal × 21 % = 2,52 → 3, dohromady 9; rekapitulace 8. Haléř nese první z největších.
    $totals = totals([standard('1.000', 12), standard('1.000', 12), standard('1.000', 12)]);

    expect(array_column($totals->lines, 'vat'))->toBe([2, 3, 3])
        ->and(array_column($totals->lines, 'base'))->toBe([12, 12, 12])
        ->and(array_column($totals->lines, 'total'))->toBe([14, 15, 15]);
});

it('haléř z rozdělení nese položka s největší částkou, ne první v pořadí', function () {
    // 10,5 → 11, 52,5 → 53, 31,5 → 32 dá 96; rekapitulace 450 × 21 % = 94,5 → 95.
    $totals = totals([standard('1.000', 50), standard('1.000', 250), standard('1.000', 150)]);

    expect(array_column($totals->lines, 'vat'))->toBe([11, 52, 32])->and($totals->vat)->toBe(95);
});

it('u cen s DPH rozdělí DPH shora a základ položky je zbytek', function () {
    // 100 × 21 / 121 = 17,36 → 17 po položkách, 51; rekapitulace 300 × 21 / 121 = 52,07 → 52.
    $totals = totals([standard('1.000', 100), standard('1.000', 100), standard('1.000', 100)], 'gross');

    expect(array_column($totals->lines, 'vat'))->toBe([18, 17, 17])
        ->and(array_column($totals->lines, 'base'))->toBe([82, 83, 83])
        ->and(array_column($totals->lines, 'total'))->toBe([100, 100, 100])
        ->and(array_column($totals->lines, 'unit_price_net'))->toBe([83, 83, 83])
        ->and(array_column($totals->lines, 'unit_price_gross'))->toBe([100, 100, 100]);
});

it('dobropis je zrcadlem faktury i v rozdělení haléřů', function () {
    $invoice = totals([standard('1.000', 12), standard('1.000', 12), standard('1.000', 12)]);
    $credit = totals([standard('-1.000', 12), standard('-1.000', 12), standard('-1.000', 12)]);

    expect(array_column($credit->lines, 'vat'))->toBe(array_map(fn (int $vat) => -$vat, array_column($invoice->lines, 'vat')))
        ->and($credit->vat)->toBe(-$invoice->vat);
});

it('jednotkovou cenu uvede bez DPH i s DPH, half-up od nuly', function (string $basis, int $unitPrice, int $net, int $gross) {
    $line = totals([standard('3.000', $unitPrice)], $basis)->lines[0];

    expect($line['unit_price_net'])->toBe($net)->and($line['unit_price_gross'])->toBe($gross);
})->with([
    // 42,30 × 21 % = 8,883 → 8,88
    'bez DPH' => ['net', 4230, 4230, 5118],
    // 400 × 21 / 121 = 69,42 → základ 330,58
    's DPH' => ['gross', 40000, 33058, 40000],
    'záporná bez DPH' => ['net', -4230, -4230, -5118],
]);

it('v každé skupině dá součet položek základ, DPH i celkem jejího řádku rekapitulace', function (string $basis, array $lines) {
    $totals = totals($lines, $basis);
    $groups = [];
    foreach ($lines as $index => $line) {
        $key = "{$line->vatMode}|{$line->vatCode}";
        $groups[$key] ??= ['base' => 0, 'vat' => 0, 'total' => 0];
        foreach (['base', 'vat', 'total'] as $amount) {
            $groups[$key][$amount] += $totals->lines[$index][$amount];
        }
        expect($totals->lines[$index]['base'] + $totals->lines[$index]['vat'])->toBe($totals->lines[$index]['total']);
    }

    expect(array_values($groups))->toBe(array_map(fn ($row) => ['base' => $row->base, 'vat' => $row->vat, 'total' => $row->total], $totals->recap));
})->with([
    'bez DPH, dvě sazby a sleva' => ['net', [standard('2.500', 1999), standard('1.333', 777, 'reduced'), standard('-1.000', 333), standard('7.000', 11, 'reduced')]],
    's DPH, dvě sazby a sleva' => ['gross', [standard('2.500', 1999), standard('1.333', 777, 'reduced'), standard('-1.000', 333), standard('7.000', 11, 'reduced')]],
    'neplátce' => ['net', [untaxed('3.000', 333), untaxed('1.000', 1)]],
    'jen sleva bez DPH' => ['net', [standard('-1.000', 50), standard('-1.000', 50), standard('-1.000', 50)]],
]);

it('ve smíšené skupině nese haléř sleva, má-li největší částku v absolutní hodnotě', function () {
    // 10,02 + 10,52 − 20,50 Kč, 21 %: po položkách 2,10 + 2,21 − 4,31 = 0, rekapitulace 0,04 × 21 % → 0,01.
    $totals = totals([standard('1.000', 1002), standard('1.000', 1052), standard('-1.000', 2050)]);

    expect(array_column($totals->lines, 'vat'))->toBe([210, 221, -430])->and($totals->vat)->toBe(1);
});

it('haléř z dělení DPH nese řádek slevy, ne položka, a dobropis je zrcadlem po řádcích (#2563)', function () {
    // 466,86 + 381,83 − 219,47 Kč, 21 %: po řádcích 98,04 + 80,18 − 46,09 = 132,13, rekapitulace 629,22 × 21 % → 132,14.
    // Haléř nese řádek s opačným znaménkem, než má součet skupiny: položky ukážou DPH ze své částky.
    $invoice = totals([standard('1.000', 46686), standard('1.000', 38183), standard('1.000', -21947)]);
    $credit = totals([standard('-1.000', 46686), standard('-1.000', 38183), standard('-1.000', -21947)]);

    expect(array_column($invoice->lines, 'vat'))->toBe([9804, 8018, -4608])->and($invoice->vat)->toBe(13214)
        ->and(array_column($credit->lines, 'vat'))->toBe([-9804, -8018, 4608])->and($credit->vat)->toBe(-13214)
        ->and(array_column($credit->lines, 'base'))->toBe([-46686, -38183, 21947]);
});

it('dva haléře: první nese řádek slevy, druhý největší položka', function () {
    // 3 × 0,12 Kč − 0,02 Kč, 21 %: po řádcích 3 × 0,03 − 0 = 0,09, rekapitulace 0,34 × 21 % → 0,07. První haléř dolů
    // nese řádek slevy (záporný jako jeho částka), druhý první z největších položek.
    $totals = totals([standard('1.000', 12), standard('1.000', 12), standard('1.000', 12), standard('1.000', -2)]);

    expect(array_column($totals->lines, 'vat'))->toBe([2, 3, 3, -1])->and($totals->vat)->toBe(7);
});

it('haléř nezmění znaménko DPH proti částce položky', function (string $negative, string $positive, array $vats) {
    // 4 × 0,02 Kč (jedna záporně), 21 %: po položkách 0, rekapitulace 0,04 × 21 % → 0,01. Haléř nedostane
    // záporná položka s nulovou DPH, i když je první z největších; dobropis je zrcadlem.
    $totals = totals([standard($negative, 2), standard($positive, 2), standard($positive, 2), standard($positive, 2)]);

    expect(array_column($totals->lines, 'vat'))->toBe($vats);
})->with([
    'faktura' => ['-1.000', '1.000', [0, 1, 0, 0]],
    'dobropis' => ['1.000', '-1.000', [0, -1, 0, 0]],
]);

it('rozdíl víc haléřů rozdělí po haléři mezi víc položek', function () {
    // 4 × 0,50 Kč, 21 %: po položkách 4 × 0,11 = 0,44, rekapitulace 2,00 × 21 % = 0,42.
    $totals = totals([standard('1.000', 50), standard('1.000', 50), standard('1.000', 50), standard('1.000', 50)]);

    expect(array_column($totals->lines, 'vat'))->toBe([10, 10, 11, 11])->and($totals->vat)->toBe(42);
});

it('položky v poli s jinými klíči spočítá v pořadí pole', function () {
    $totals = totals([3 => standard('1.000', 10000, 'reduced'), 1 => standard('1.000', 10000)]);

    expect(array_column($totals->lines, 'vat_rate_bp'))->toBe([1200, 2100]);
});
