<?php

use App\Domain\Crystallization\References\Reference;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Documents\VatRates\DefaultVatCode;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\PriceListItem;
use App\Support\Time\LocalDate;
use Tests\Support\Dictation\PreviewBlocks as P;
use Tests\Support\Documents\GoldenTotals;
use Tests\TestCase;

/*
 * Náhled částek (#115) nad golden fixtures #46: blok, jehož řádky jsou řádky fixture, dá na haléř
 * tytéž součty jako `DocumentTotals`. Režim DPH náhledu určuje plátcovství firmy, proto § 92e
 * náhled nemá; záporné množství je v krystalizaci otázka, ne dobropis.
 */

uses(TestCase::class);

/** Fixtures, které náhled umí: plátce i neplátce, oba základy ceny, změna sazby. */
const PREVIEW_GOLDEN = ['payer-net', 'payer-gross', 'non-payer', 'rate-change-before', 'rate-change-after', 'payer-net-split', 'payer-gross-split'];

/**
 * Fixtures mimo test volných položek a proč. Volná položka plátce má výchozí sazbu firmy, tedy základní
 * ({@see DefaultVatCode}); fixture se sníženou sazbou ji mít nemůže.
 */
const PREVIEW_FREE_OUTSIDE = [
    'payer-net-split' => 'snížená sazba vedle základní: volná položka plátce má jen výchozí základní sazbu',
    'rate-change-before' => 'snížená sazba: volná položka plátce má jen výchozí základní sazbu',
    'rate-change-after' => 'snížená sazba: volná položka plátce má jen výchozí základní sazbu',
    'payer-gross-split' => 'sleva: zápornou řečenou cenu náhled nespočítá (#1162), z ceníku ano',
];

/** Fixtures mimo náhled a proč. */
const PREVIEW_OUTSIDE = [
    'cash' => 'náhled počítá jako převod, bez hotovostního zaokrouhlení',
    'credit-note' => 'záporné množství je otázka',
    'reverse-charge-92e' => 'režim určuje plátcovství firmy',
];

/**
 * Ceny firmy z fixture: každý řádek je položka ceníku `item-<n>`, plátce je firma se sazbou.
 *
 * @param  array<string, mixed>  $input
 */
function goldenPrices(array $input): CompanyPrices
{
    /** @var list<array{quantity: string, unit_price: int, vat_mode: string, vat_code: string|null, unit: string}> $lines */
    $lines = $input['lines'];
    $items = array_map(fn (array $line, int $n) => P::item("item-{$n}", $line['unit_price'], $line['vat_code'], $line['unit']), $lines, array_keys($lines));

    /** @var list<array{code: string, rate_bp: int, valid_from: string, valid_until: string|null}> $rates */
    $rates = $input['rates'];

    return new CompanyPrices($items, (string) $input['price_basis'], $lines[0]['vat_code'] !== null, LocalDate::fromString((string) $input['taxable_date']), new VatRateSchedule($rates));
}

/**
 * Řádky bloku z řádků fixture: `$row` dostane řádek fixture a jeho pořadí.
 *
 * @param  array<string, mixed>  $input
 * @param  Closure(array{quantity: string, unit_price: int, unit: string}, int): array<string, array<string, mixed>>  $row
 * @return array<string, array<string, array<string, mixed>>>
 */
function goldenRows(array $input, Closure $row): array
{
    /** @var list<array{quantity: string, unit_price: int, unit: string}> $lines */
    $lines = $input['lines'];
    $rows = [];

    foreach ($lines as $n => $line) {
        $rows['r'.($n + 1)] = $row($line, $n);
    }

    return $rows;
}

/** @param  array<string, mixed>  $input */
function goldenPreview(array $input, Closure $row, ?CompanyPrices $prices = null): array
{
    $preview = app(Totals::class)->preview(P::block(goldenRows($input, $row)), $prices ?? goldenPrices($input));

    expect($preview->complete())->toBeTrue();

    return $preview->totals->toArray();
}

dataset('preview golden', fn () => array_map(fn (string $name) => [GoldenTotals::all()[$name]], array_combine(PREVIEW_GOLDEN, PREVIEW_GOLDEN)));

dataset('preview golden free', function () {
    $names = array_values(array_diff(PREVIEW_GOLDEN, array_keys(PREVIEW_FREE_OUTSIDE)));

    return array_map(fn (string $name) => [GoldenTotals::all()[$name]], array_combine($names, $names));
});

it('položky z ceníku dají součty golden fixture na haléř', function (array $case) {
    $listed = fn (array $line, int $n) => ['item' => P::listed("item-{$n}"), 'quantity' => P::quantity((float) $line['quantity']), 'unit' => P::unit($line['unit'])];

    expect(goldenPreview($case['input'], $listed))->toBe($case['expected']);
})->with('preview golden');

it('volné položky s řečenou cenou za jednotku dají součty golden fixture na haléř', function (array $case) {
    $free = fn (array $line) => ['item' => P::free(), 'quantity' => P::quantity((float) $line['quantity']), 'price' => P::price($line['unit_price'])];

    expect(goldenPreview($case['input'], $free))->toBe($case['expected']);
})->with('preview golden free');

it('každá golden fixture je v náhledu, nebo má důvod, proč ne', function () {
    $names = array_keys(GoldenTotals::all());
    sort($names);
    $covered = [...PREVIEW_GOLDEN, ...array_keys(PREVIEW_OUTSIDE)];
    sort($covered);

    expect($covered)->toBe($names);
});

it('dobropis z fixture náhled nespočítá: záporné množství je neznámá částka', function () {
    $input = GoldenTotals::all()['credit-note']['input'];
    $rows = goldenRows($input, fn (array $line, int $n) => ['item' => P::listed("item-{$n}"), 'quantity' => P::quantity((float) $line['quantity'])]);

    expect(app(Totals::class)->preview(P::block($rows), goldenPrices($input))->unknownRows)->toBe(['r1']);
});

it('hotovost z fixture: náhled má stejné celkem, ale bez hotovostního zaokrouhlení', function () {
    $case = GoldenTotals::all()['cash'];
    $listed = fn (array $line, int $n) => ['item' => P::listed("item-{$n}"), 'quantity' => P::quantity((float) $line['quantity'])];

    expect(goldenPreview($case['input'], $listed))->toBe([
        ...$case['expected'],
        'cash_rounding' => 0,
        'payable' => $case['expected']['total'],
    ])->and($case['expected']['cash_rounding'])->not->toBe(0);
});

it('ceny firmy najdou položku jen podle odkazu do ceníku, ne podle id jiného druhu', function () {
    $prices = goldenPrices(GoldenTotals::all()['payer-net']['input']);

    expect($prices->item(new Reference('person', 'item-0')))->toBeNull()
        ->and($prices->item(new Reference('item', 'item-0')))->toBeInstanceOf(PriceListItem::class);
});
