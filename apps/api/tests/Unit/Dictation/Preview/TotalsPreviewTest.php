<?php

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\Appointment\AppointmentSentence;
use App\Domain\Crystallization\Sentences\Item\ItemSentence;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Dictation\Preview\PricedLine;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\PriceListItem;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\TestCase;

/*
 * Náhled částek bloku z diktátu (#115), šev 1: čistá funkce `Totals::preview` nad blokem
 * a cenami firmy. Peníze počítá `DocumentTotals`; golden fixtures #46 jsou v `TotalsGoldenTest`.
 */

uses(TestCase::class);

/** @param  array<string, array<string, array<string, mixed>>>  $rows */
function previewOf(array $rows, ?CompanyPrices $prices = null, array $unclear = [], ?string $kind = 'invoice'): TotalsPreview
{
    return app(Totals::class)->preview(P::block($rows, $kind, $unclear), $prices ?? P::prices([P::item()]));
}

it('řečená cena jiná než ceník platí pro řádek faktury bez otázky a řádek ji nese vedle ceny ceníku', function () {
    $preview = previewOf(['r1' => ['item' => P::listed(), 'quantity' => P::quantity(20), 'unit' => P::unit('square_metre'), 'price' => P::price(38000)]]);

    expect($preview->totals->total)->toBe(760000)
        ->and($preview->complete())->toBeTrue()
        ->and($preview->toArray()['lines'])->toBe([['row_id' => 'r1', 'amount' => 760000, 'vat_rate_bp' => 0, 'price' => ['origin' => 'said', 'amount' => 38000, 'relation' => 'per_unit', 'list_unit_price' => 35000]]]);
});

it('položka z ceníku bez řečené ceny nebo s cenou ceníku se počítá cenou ceníku', function (array $price) {
    $preview = previewOf(['r1' => ['item' => P::listed(), 'quantity' => P::quantity(20), ...$price]]);

    expect($preview->toArray()['lines'])->toBe([['row_id' => 'r1', 'amount' => 700000, 'vat_rate_bp' => 0, 'price' => ['origin' => 'price_list', 'amount' => 35000, 'relation' => 'per_unit']]]);
})->with([
    'bez řečené ceny' => [[]],
    'řečená cena za jednotku stejná jako ceník' => [['price' => P::price(35000)]],
]);

it('řečená cena za celý řádek u položky z ceníku se počítá jednou a nese cenu ceníku za jednotku', function (int $amount) {
    $preview = previewOf(['r1' => ['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => P::price($amount, 'per_line')]]);

    expect($preview->toArray()['lines'])->toBe([['row_id' => 'r1', 'amount' => $amount, 'vat_rate_bp' => 0, 'price' => ['origin' => 'said', 'amount' => $amount, 'relation' => 'per_line', 'list_unit_price' => 35000]]]);
})->with([
    'jiná částka' => [650000],
    // Za řádek 350 Kč není cena ceníku 350 Kč/m²: dvacet metrů by jinak stálo 7 000 Kč.
    'stejné číslo jako cena ceníku za jednotku' => [35000],
]);

it('řádek bez řečené ceny nese položku ceníku a cenu náhledu; řádek s řečenou cenou, i ve výši ceníku, a volná položka ne', function () {
    $preview = previewOf([
        'r1' => ['item' => P::listed(), 'quantity' => P::quantity(20)],
        'r2' => ['item' => P::listed(), 'quantity' => P::quantity(2), 'price' => P::price(38000)],
        'r3' => ['item' => P::free(), 'price' => P::price(50000, 'per_line')],
        'r4' => ['item' => P::listed(), 'quantity' => P::quantity(1), 'price' => P::price(35000)],
    ]);

    expect($preview->listPrices)->toEqual(['r1' => new PreviewedPrice(P::VINYL, 35000)])
        // Řečených 350 Kč se počítá jako cena ceníku, ale změna ceníku se řemeslníka neptá (#1162).
        ->and($preview->toArray()['lines'][3]['price']['origin'])->toBe('price_list');
});

it('řečená cena platí se sazbou položky ceníku', function () {
    $preview = previewOf(['r1' => ['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => P::price(38000)]], P::prices([P::item(vatCode: 'standard')], vatPayer: true));

    expect($preview->totals->base)->toBe(760000)
        ->and($preview->totals->total)->toBe(919600)
        ->and($preview->toArray()['lines'][0]['vat_rate_bp'])->toBe(2100);
});

it('volná položka nese řečenou cenu bez ceny ceníku', function () {
    $preview = previewOf(['r1' => ['item' => P::free(), 'quantity' => P::quantity(3), 'price' => P::price(140000)]]);

    expect($preview->toArray()['lines'][0]['price'])->toBe(['origin' => 'said', 'amount' => 140000, 'relation' => 'per_unit']);
});

it('položka z ceníku bez řečené jednotky se počítá v jednotce položky', function () {
    expect(previewOf(['r1' => ['item' => P::listed(), 'quantity' => P::quantity(2.5)]])->totals->total)->toBe(87500);
});

it('volná položka se počítá cenou řečenou podle vztahu', function (array $price, int $total) {
    $preview = previewOf(['r1' => ['item' => P::free(), 'quantity' => P::quantity(3), 'price' => $price]]);

    expect($preview->totals->total)->toBe($total)->and($preview->complete())->toBeTrue();
})->with([
    'za jednotku: množství krát cena' => [P::price(140000, 'per_unit'), 420000],
    'za řádek: cena jednou, množství se nenásobí' => [P::price(140000, 'per_line'), 140000],
]);

it('volná položka za řádek nepotřebuje množství', function () {
    expect(previewOf(['r1' => ['item' => P::free(), 'price' => P::price(140000, 'per_line')]])->totals->total)->toBe(140000);
});

it('neúplný blok dá součet známých řádků označený jako neúplný', function () {
    $preview = previewOf([
        'r1' => ['item' => P::listed(), 'quantity' => P::quantity(20)],
        'r2' => ['item' => P::free(), 'price' => P::price(140000, 'unclear')],
        'r3' => ['item' => P::free(), 'price' => P::price(50000, 'per_line')],
    ]);

    expect($preview->complete())->toBeFalse()
        ->and($preview->unknownRows)->toBe(['r2'])
        ->and($preview->rows)->toBe(['r1', 'r3'])
        ->and($preview->totals->total)->toBe(750000);
});

it('řádek, jehož částku nejde spočítat, v součtu není a nespadne', function (array $row, array $unclear = []) {
    $preview = previewOf(['r1' => $row], unclear: $unclear);

    expect($preview->unknownRows)->toBe(['r1'])
        ->and($preview->complete())->toBeFalse()
        ->and($preview->totals->total)->toBe(0);
})->with([
    'nejasný vztah ceny' => [['item' => P::free(), 'quantity' => P::quantity(3), 'price' => P::price(140000, 'unclear')]],
    'volná položka bez ceny' => [['item' => P::free(), 'quantity' => P::quantity(3)]],
    'volná položka za jednotku bez množství' => [['item' => P::free(), 'price' => P::price(140000)]],
    'řádek bez položky' => [['quantity' => P::quantity(3), 'price' => P::price(140000)]],
    'položka z ceníku bez množství' => [['item' => P::listed()]],
    'položka mimo potvrzený ceník' => [['item' => P::listed('019a0000-0000-7000-8000-00000000ffff'), 'quantity' => P::quantity(2)]],
    'jiná jednotka než v ceníku' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'unit' => P::unit('metre')]],
    'nulové množství' => [['item' => P::listed(), 'quantity' => P::quantity(0)]],
    'záporné množství' => [['item' => P::listed(), 'quantity' => P::quantity(-1)]],
    'množství mimo numeric(12,3)' => [['item' => P::listed(), 'quantity' => P::quantity(10_000_000_000)]],
    'nejasné množství s hodnotou' => [['item' => P::listed(), 'quantity' => P::quantity(20)], [RowSlot::key('r1', 'quantity')]],
    'záporná řečená cena není sleva' => [['item' => P::free(), 'price' => P::price(-50000, 'per_line')]],
    'řečená cena těsně pod nulou' => [['item' => P::free(), 'quantity' => P::quantity(1), 'price' => P::price(-1)]],
    'řečená cena nad mezí ceny' => [['item' => P::free(), 'quantity' => P::quantity(1), 'price' => P::price(PriceListItem::MAX_PRICE + 1)]],
    'obří řečená cena' => [['item' => P::free(), 'quantity' => P::quantity(2), 'price' => P::price(PHP_INT_MAX)]],
    // Řečená cena, se kterou počítat nejde, cenu ceníku tiše nevrátí.
    'položka z ceníku s nejasným vztahem řečené ceny' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => P::price(38000, 'unclear')]],
    'položka z ceníku se zápornou řečenou cenou' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => P::price(-38000)]],
    'položka z ceníku s řečenou cenou nad mezí ceny' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => P::price(PriceListItem::MAX_PRICE + 1)]],
    'položka z ceníku s cenou bez částky' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => ['kind' => 'price', 'relation' => 'per_unit']]],
    'položka z ceníku s částkou, která není celé číslo' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => ['kind' => 'price', 'amount' => 38000.0, 'relation' => 'per_unit']]],
    'položka z ceníku s částkou ceníku jako desetinným číslem' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => ['kind' => 'price', 'amount' => 35000.0, 'relation' => 'per_unit']]],
    'položka z ceníku s řečenou cenou a nejasnou cenou ve slotu' => [['item' => P::listed(), 'quantity' => P::quantity(20), 'price' => P::price(38000)], [RowSlot::key('r1', 'price')]],
]);

it('řečená cena na mezích ceny se počítá', function (int $amount) {
    $preview = previewOf(['r1' => ['item' => P::free(), 'price' => P::price($amount, 'per_line')]]);

    expect($preview->complete())->toBeTrue()->and($preview->totals->total)->toBe($amount);
})->with([
    'nula' => [0],
    'mez ceny ceníku' => [PriceListItem::MAX_PRICE],
]);

it('sazba, která nesedí k plátcovství, je neznámá částka, ne výjimka', function (CompanyPrices $prices, array $row) {
    expect(previewOf(['r1' => $row], $prices)->unknownRows)->toBe(['r1']);
})->with([
    'plátce, položka ceníku bez sazby' => [fn () => P::prices([P::item()], vatPayer: true), ['item' => P::listed(), 'quantity' => P::quantity(1)]],
    'neplátce, položka ceníku se sazbou' => [fn () => P::prices([P::item(vatCode: 'standard')]), ['item' => P::listed(), 'quantity' => P::quantity(1)]],
    'sazba pro den plnění neplatí' => [fn () => P::prices([P::item(vatCode: 'reduced')], vatPayer: true, taxableDate: '2012-06-01'), ['item' => P::listed(), 'quantity' => P::quantity(1)]],
    'kód sazby, který tabulka nezná' => [fn () => P::prices([P::item(vatCode: 'super_reduced')], vatPayer: true), ['item' => P::listed(), 'quantity' => P::quantity(1)]],
]);

it('neplatná sazba jednoho řádku nechá ostatní řádky v součtu', function () {
    $preview = previewOf([
        'r1' => ['item' => P::listed(), 'quantity' => P::quantity(20)],
        'r2' => ['item' => P::listed('019a0000-0000-7000-8000-000000000002'), 'quantity' => P::quantity(1)],
    ], P::prices([P::item(vatCode: 'standard'), P::item('019a0000-0000-7000-8000-000000000002', vatCode: 'super_reduced')], vatPayer: true));

    expect($preview->unknownRows)->toBe(['r2'])
        ->and($preview->totals->total)->toBe(847000);
});

it('neplátce spočítá volnou položku bez sazby', function () {
    expect(previewOf(['r1' => ['item' => P::free(), 'quantity' => P::quantity(1), 'price' => P::price(140000)]])->complete())->toBeTrue();
});

it('plátce spočítá volnou položku výchozí sazbou firmy, položku z ceníku její sazbou', function () {
    $preview = previewOf([
        'r1' => ['item' => P::free(), 'quantity' => P::quantity(1), 'price' => P::price(100000)],
        'r2' => ['item' => P::listed(), 'quantity' => P::quantity(1)],
    ], P::prices([P::item(vatCode: 'reduced')], vatPayer: true));

    expect($preview->complete())->toBeTrue()
        ->and(array_map(fn (array $line) => $line['vat_rate_bp'], $preview->toArray()['lines']))->toBe([2100, 1200])
        ->and(array_map(fn (PricedLine $line) => $line->vatEstimated, $preview->pricedLines))->toBe([true, false]);
});

it('neplátce: volná položka bez sazby není odhad', function () {
    expect(previewOf(['r1' => ['item' => P::free(), 'quantity' => P::quantity(1), 'price' => P::price(140000)]])->pricedLines[0]->vatEstimated)->toBeFalse();
});

it('součet mimo rozsah je odmítnutí s kódem', function () {
    $row = ['item' => P::free(), 'quantity' => P::quantity(2000), 'price' => P::price(PriceListItem::MAX_PRICE)];

    expect(fn () => previewOf(['r1' => $row]))->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe('amount_out_of_range'));
});

it('výsledek je označený jako náhled, s úplností a row_id u každé částky', function () {
    $preview = previewOf([
        'r1' => ['item' => P::listed(), 'quantity' => P::quantity(20)],
        'r2' => ['item' => P::listed()],
    ], P::prices([P::item(vatCode: 'standard')], vatPayer: true));

    expect($preview->toArray())->toBe([
        'preview' => true,
        'complete' => false,
        'unknown_rows' => ['r2'],
        'price_basis' => 'net',
        'lines' => [['row_id' => 'r1', 'amount' => 700000, 'vat_rate_bp' => 2100, 'price' => ['origin' => 'price_list', 'amount' => 35000, 'relation' => 'per_unit']]],
        'recap' => [['vat_mode' => 'standard', 'vat_code' => 'standard', 'vat_rate_bp' => 2100, 'base' => 700000, 'vat' => 147000, 'total' => 847000]],
        'base' => 700000,
        'vat' => 147000,
        'total' => 847000,
        'cash_rounding' => 0,
        'payable' => 847000,
        'notices' => [],
    ]);
});

it('výstup nese základ ceny firmy', function (string $basis) {
    $preview = previewOf(['r1' => ['item' => P::listed(), 'quantity' => P::quantity(20)]], P::prices([P::item()], priceBasis: $basis));

    expect($preview->toArray()['price_basis'])->toBe($basis);
})->with(['net', 'gross']);

it('blok bez řádků dá prázdný úplný náhled', function (?string $kind) {
    $preview = previewOf([], kind: $kind);

    expect($preview->complete())->toBeTrue()
        ->and($preview->rows)->toBe([])
        ->and($preview->totals->payable)->toBe(0);
})->with([
    'blok před prvním oknem' => [null],
    'termín' => [AppointmentSentence::NAME],
]);

it('náhled má jen druh věty, jehož řádky jsou doklad', function (?string $kind) {
    $block = P::block(['r1' => ['item' => P::free(), 'price' => P::price(50000, 'per_line')]], $kind);

    expect(app(Totals::class)->current($block))->toBeNull();
})->with([
    'položka ceníku' => [ItemSentence::NAME],
    'termín' => [AppointmentSentence::NAME],
    'blok před prvním oknem' => [null],
]);
