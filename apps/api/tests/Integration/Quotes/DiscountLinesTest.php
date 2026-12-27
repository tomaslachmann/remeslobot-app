<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Sleva jako řádek nabídky (zakladatel 27. 12. 2026, #2444): tabulka peněz na haléř. Ceny položek se nemění; sleva
 * z celé nabídky je řádek na konci, sleva na položku řádek pod ní, se zápornou částkou a režimem a sazbou DPH položek,
 * ze kterých odečítá. Očekávané částky jsou spočítané nezávisle na kódu (ručně a skriptem mimo repo), v haléřích.
 *
 * Nabídky: „obklad“ 20 × 350 Kč, „montáž“ 10 × 100 Kč.
 *
 * | Situace | Řádky slevy | Základ, DPH, k zaplacení |
 * |---|---|---|
 * | neplátce 7 000 Kč, 500 Kč | −500 | 6 500 |
 * | neplátce, 10 % | −700 | 6 300 |
 * | plátce 21 % (8 470 s DPH), 500 Kč s DPH | −413,22 | 6 586,78 + 1 383,22 = 7 970 |
 * | plátce 21 % + 12 % (9 590 s DPH), 500 Kč s DPH | −364,97 (21 %), −52,13 (12 %) | 7 582,90 + 1 507,10 = 9 090 |
 * | totéž, 500 Kč bez DPH | −437,50, −62,50 | 7 500 + 1 490,63 = 8 990,63 |
 * | totéž, 10 % | −700, −100 | 7 200 + 1 431 = 8 631 |
 * | přenesená povinnost + 21 % (8 210), 500 Kč s DPH | −426,31 (přenesená), −60,90 (21 %) | 7 512,79 + 197,21 = 7 710 |
 * | ceny s daní, 21 % + 12 % (8 000), 500 Kč s DPH | −437,50, −62,50 | 6 260,60 + 1 239,40 = 7 500 |
 * | totéž, 500 Kč bez DPH | −524,12, −74,87 | 6 177,98 + 1 223,03 = 7 401,01 |
 * | plátce 21 % 1 000 Kč (1 210), 100 Kč s DPH | −82,65 | 917,35 + 192,64 = 1 109,99 (haléř ve prospěch zákazníka) |
 * | 10 % na obklad | −700 pod obkladem | 7 300 + 1 443 = 8 743 |
 * | 300 Kč s DPH na montáž (12 %) | −267,86 pod montáží | 7 732,14 + 1 557,86 = 9 290 |
 * | celá cena 9 590 Kč | −7 000, −1 000 | 0 |
 * | hotově 3 × 333,33 (21 %) + 100,01 (12 %), 100 Kč | −75,64, −7,56 | 1 016,80 + 205,20 = 1 222 |
 * | 10 % na obklad a 500 Kč s DPH z celé nabídky | −700; −360,29, −57,19 | 6 882,52 + 1 360,48 = 8 243 |
 * | dvě slevy z celé nabídky za sebou (neplátce): 500 Kč a 10 % | −500, −650 | 5 850 |
 * | 10 % z celé nabídky a sleva na položku | nezapíše se nic: není jasné, z čeho se procenta počítají |
 * | sleva větší než cena, sleva pod haléř, dvě položky téhož názvu | nezapíše se nic |
 * | položka slevy v nabídce není | sleva zmizí s ní |
 */

uses(CleanDatabase::class);

const DISCOUNT_LINES_TWO_RATES = [['Obklad', '20.000', 35000, 'standard', 'standard'], ['Montáž', '10.000', 10000, 'standard', 'reduced']];
const DISCOUNT_LINES_NON_PAYER = [['Obklad', '20.000', 35000, 'non_payer', null]];

/**
 * Řádky nabídky `[název, cena za řádek, kód sazby]` a `[základ, DPH, k zaplacení]` po slevách.
 *
 * @param  list<array{string, string, int, string, ?string}>  $lines  název, množství, cena za jednotku, režim DPH a kód sazby
 * @param  list<AppliedDiscount>  $discounts
 * @return array{0: list<array{string, int, ?string}>, 1: array{int, int, int}}
 */
function discountLinesPriced(array $lines, array $discounts, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless): array
{
    $content = new QuoteContent(array_map(fn (array $line) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said'), $lines), $basis, '2026-11-05', '2026-12-05', $payment, $discounts);
    [$rows, $totals] = CompanyContext::run(Companies::create('Hájek podlahy')->id, fn () => $content->priced());

    return [
        array_map(fn (QuoteLine $row) => [$row->name, $row->unitPrice, $row->vatCode], array_values(array_filter($rows, fn (QuoteLine $row) => $row->origin === QuoteLine::DISCOUNT))),
        [$totals->base, $totals->vat, $totals->payable],
    ];
}

function wholeDiscount(Discount $discount): AppliedDiscount
{
    return new AppliedDiscount($discount, new WholeQuote);
}

function itemDiscount(Discount $discount, string $item): AppliedDiscount
{
    return new AppliedDiscount($discount, new QuoteItem($item));
}

it('sleva z celé nabídky je řádek na konci, u víc sazeb řádek na každou', function (array $lines, array $setup, Discount $discount, array $rows, array $totals) {
    expect(discountLinesPriced($lines, [wholeDiscount($discount)], ...$setup))->toBe([$rows, $totals]);
})->with([
    'neplátce, 500 Kč' => [DISCOUNT_LINES_NON_PAYER, [], new AmountDiscount(50000), [['Sleva 500 Kč', -50000, null]], [650000, 0, 650000]],
    'neplátce, 10 %' => [DISCOUNT_LINES_NON_PAYER, [], new PercentDiscount(1000), [['Sleva 10 %', -70000, null]], [630000, 0, 630000]],
    'plátce 21 %, 500 Kč s DPH' => [[['Obklad', '20.000', 35000, 'standard', 'standard']], [], new AmountDiscount(50000), [['Sleva 500 Kč s DPH', -41322, 'standard']], [658678, 138322, 797000]],
    'plátce 21 % a 12 %, 500 Kč s DPH' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(50000), [['Sleva 500 Kč s DPH', -36497, 'standard'], ['Sleva 500 Kč s DPH', -5213, 'reduced']], [758290, 150710, 909000]],
    'plátce 21 % a 12 %, 500 Kč bez DPH' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(50000, beforeVat: true), [['Sleva 500 Kč bez DPH', -43750, 'standard'], ['Sleva 500 Kč bez DPH', -6250, 'reduced']], [750000, 149063, 899063]],
    'plátce 21 % a 12 %, 10 %' => [DISCOUNT_LINES_TWO_RATES, [], new PercentDiscount(1000), [['Sleva 10 %', -70000, 'standard'], ['Sleva 10 %', -10000, 'reduced']], [720000, 143100, 863100]],
    'plátce 21 % a 12 %, 7,5 %' => [DISCOUNT_LINES_TWO_RATES, [], new PercentDiscount(750), [['Sleva 7,5 %', -52500, 'standard'], ['Sleva 7,5 %', -7500, 'reduced']], [740000, 147075, 887075]],
    'plátce 21 % a 12 %, 250 Kč s DPH' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(25000), [['Sleva 250 Kč s DPH', -18248, 'standard'], ['Sleva 250 Kč s DPH', -2607, 'reduced']], [779145, 154855, 934000]],
    'přenesená povinnost a 21 %, 500 Kč s DPH' => [[['Obklad', '20.000', 35000, 'reverse_charge_92e', null], ['Montáž', '10.000', 10000, 'standard', 'standard']], [], new AmountDiscount(50000), [['Sleva 500 Kč s DPH', -42631, null], ['Sleva 500 Kč s DPH', -6090, 'standard']], [751279, 19721, 771000]],
    'ceny s daní, 500 Kč s DPH' => [DISCOUNT_LINES_TWO_RATES, ['gross'], new AmountDiscount(50000), [['Sleva 500 Kč s DPH', -43750, 'standard'], ['Sleva 500 Kč s DPH', -6250, 'reduced']], [626060, 123940, 750000]],
    'ceny s daní, 500 Kč bez DPH' => [DISCOUNT_LINES_TWO_RATES, ['gross'], new AmountDiscount(50000, beforeVat: true), [['Sleva 500 Kč bez DPH', -52412, 'standard'], ['Sleva 500 Kč bez DPH', -7487, 'reduced']], [617798, 122303, 740101]],
    // 100 Kč s DPH je 82,6446 Kč bez DPH: řádek −82,65 Kč, zákazník zaplatí o haléř míň a nic se nedohání.
    'plátce 21 %, 100 Kč s DPH z 1 210 Kč' => [[['Montáž', '1.000', 100000, 'standard', 'standard']], [], new AmountDiscount(10000), [['Sleva 100 Kč s DPH', -8265, 'standard']], [91735, 19264, 110999]],
    'celá cena' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(959000), [['Sleva 9 590 Kč s DPH', -700000, 'standard'], ['Sleva 9 590 Kč s DPH', -100000, 'reduced']], [0, 0, 0]],
    'hotově, 100 Kč s DPH z 1 322 Kč' => [[['Obklad', '3.000', 33333, 'standard', 'standard'], ['Montáž', '1.000', 10001, 'standard', 'reduced']], ['net', PaymentMethod::Cash], new AmountDiscount(10000), [['Sleva 100 Kč s DPH', -7564, 'standard'], ['Sleva 100 Kč s DPH', -756, 'reduced']], [101680, 20520, 122200]],
    'tři položky po 333,33 Kč, 100 Kč' => [array_map(fn (int $i) => ["Montáž {$i}", '1.000', 33333, 'non_payer', null], [1, 2, 3]), [], new AmountDiscount(10000), [['Sleva 100 Kč', -10000, null]], [89999, 0, 89999]],
    'tři položky po 333,33 Kč, 10 %' => [array_map(fn (int $i) => ["Montáž {$i}", '1.000', 33333, 'non_payer', null], [1, 2, 3]), [], new PercentDiscount(1000), [['Sleva 10 %', -10000, null]], [89999, 0, 89999]],
    '29 × 250 ve 12 % a 16 × 120 ve 21 %, 100 Kč s DPH' => [[['Obklad', '29.000', 25000, 'standard', 'reduced'], ['Montáž', '16.000', 12000, 'standard', 'standard']], [], new AmountDiscount(10000), [['Sleva 100 Kč s DPH', -6942, 'reduced'], ['Sleva 100 Kč s DPH', -1839, 'standard']], [908219, 126101, 1034320]],
]);

it('sleva na položku je řádek hned pod ní a počítá se jen z ní', function (array $lines, array $setup, AppliedDiscount $discount, array $names, array $rows, array $totals) {
    $content = new QuoteContent(array_map(fn (array $line) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said'), $lines), $setup[0] ?? 'net', '2026-11-05', '2026-12-05', discounts: [$discount]);
    $order = CompanyContext::run(Companies::create('Novák obklady')->id, fn () => array_map(fn (QuoteLine $row) => $row->name, $content->priced()[0]));

    expect($order)->toBe($names)
        ->and(discountLinesPriced($lines, [$discount], ...$setup))->toBe([$rows, $totals]);
})->with([
    '10 % na obklad' => [DISCOUNT_LINES_TWO_RATES, [], itemDiscount(new PercentDiscount(1000), 'Obklad'), ['Obklad', 'Sleva 10 % – Obklad', 'Montáž'], [['Sleva 10 % – Obklad', -70000, 'standard']], [730000, 144300, 874300]],
    '300 Kč s DPH na montáž' => [DISCOUNT_LINES_TWO_RATES, [], itemDiscount(new AmountDiscount(30000), 'Montáž'), ['Obklad', 'Montáž', 'Sleva 300 Kč s DPH – Montáž'], [['Sleva 300 Kč s DPH – Montáž', -26786, 'reduced']], [773214, 155786, 929000]],
    'neplátce, 300 Kč na montáž' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [], itemDiscount(new AmountDiscount(30000), 'Montáž'), ['Obklad', 'Montáž', 'Sleva 300 Kč – Montáž'], [['Sleva 300 Kč – Montáž', -30000, null]], [770000, 0, 770000]],
    // Obě položky jsou v jedné skupině rekapitulace: procenta se přesto počítají jen z obkladu.
    'neplátce, 10 % na obklad' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [], itemDiscount(new PercentDiscount(1000), 'Obklad'), ['Obklad', 'Sleva 10 % – Obklad', 'Montáž'], [['Sleva 10 % – Obklad', -70000, null]], [730000, 0, 730000]],
    'celá cena položky' => [DISCOUNT_LINES_TWO_RATES, [], itemDiscount(new AmountDiscount(112000), 'Montáž'), ['Obklad', 'Montáž', 'Sleva 1 120 Kč s DPH – Montáž'], [['Sleva 1 120 Kč s DPH – Montáž', -100000, 'reduced']], [700000, 147000, 847000]],
    // Dvě položky v téže sazbě: sleva se počítá jen z ceny té druhé (1 210 Kč s DPH).
    'dvě položky v téže sazbě, 300 Kč s DPH z druhé' => [[['Obklad', '20.000', 35000, 'standard', 'standard'], ['Montáž', '1.000', 100000, 'standard', 'standard']], [], itemDiscount(new AmountDiscount(30000), 'Montáž'), ['Obklad', 'Montáž', 'Sleva 300 Kč s DPH – Montáž'], [['Sleva 300 Kč s DPH – Montáž', -24793, 'standard']], [775207, 162793, 938000]],
    'ceny s daní, 10 % na montáž' => [DISCOUNT_LINES_TWO_RATES, ['gross'], itemDiscount(new PercentDiscount(1000), 'Montáž'), ['Obklad', 'Montáž', 'Sleva 10 % – Montáž'], [['Sleva 10 % – Montáž', -10000, 'reduced']], [658869, 131131, 790000]],
]);

it('víc slev: každá se počítá z ceny, jak po předchozích zůstala, sleva na položku první', function (array $lines, array $discounts, array $rows, array $totals) {
    expect(discountLinesPriced($lines, $discounts))->toBe([$rows, $totals]);
})->with([
    // Obklad po slevě 6 300 Kč, nabídka 8 743 Kč s DPH; 500 Kč s DPH se dělí 7 623 : 1 120.
    'sleva v korunách z celé nabídky řečená dřív než 10 % na obklad' => [DISCOUNT_LINES_TWO_RATES, [wholeDiscount(new AmountDiscount(50000)), itemDiscount(new PercentDiscount(1000), 'Obklad')], [['Sleva 10 % – Obklad', -70000, 'standard'], ['Sleva 500 Kč s DPH', -36029, 'standard'], ['Sleva 500 Kč s DPH', -5719, 'reduced']], [688252, 136048, 824300]],
    'dvě slevy z celé nabídky v korunách' => [DISCOUNT_LINES_NON_PAYER, [wholeDiscount(new AmountDiscount(50000)), wholeDiscount(new AmountDiscount(100000))], [['Sleva 500 Kč', -50000, null], ['Sleva 1 000 Kč', -100000, null]], [550000, 0, 550000]],
    'koruny a pak procenta z celé nabídky' => [DISCOUNT_LINES_NON_PAYER, [wholeDiscount(new AmountDiscount(50000)), wholeDiscount(new PercentDiscount(1000))], [['Sleva 500 Kč', -50000, null], ['Sleva 10 %', -65000, null]], [585000, 0, 585000]],
]);

it('sleva, která nejde zapsat jednoznačně, se nezapíše vůbec', function (array $lines, array $discounts, string $code, string $reason) {
    expect(fn () => discountLinesPriced($lines, $discounts))->toThrow(function (Rejection $rejection) use ($code, $reason) {
        expect([$rejection->reasonCode, $rejection->getMessage()])->toBe([$code, $reason]);
    });
})->with([
    'větší než cena nabídky' => [DISCOUNT_LINES_NON_PAYER, [wholeDiscount(new AmountDiscount(700001))], Discount::OVER_PRICE, 'Sleva 7 000,01 Kč je větší než cena 7 000 Kč, ze které se odečítá.'],
    'větší než cena položky' => [DISCOUNT_LINES_TWO_RATES, [itemDiscount(new AmountDiscount(112001), 'Montáž')], Discount::OVER_PRICE, 'Sleva 1 120,01 Kč je větší než cena 1 120 Kč, ze které se odečítá.'],
    'větší než cena položky, i když nabídka na ni stačí' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [itemDiscount(new AmountDiscount(100001), 'Montáž')], Discount::OVER_PRICE, 'Sleva 1 000,01 Kč je větší než cena 1 000 Kč, ze které se odečítá.'],
    'větší než cena po slevě na položku' => [DISCOUNT_LINES_NON_PAYER, [itemDiscount(new PercentDiscount(5000), 'Obklad'), wholeDiscount(new AmountDiscount(350001))], Discount::OVER_PRICE, 'Sleva 3 500,01 Kč je větší než cena 3 500 Kč, ze které se odečítá.'],
    'procenta pod haléř' => [[['Hmoždinka', '1.000', 40, 'non_payer', null]], [wholeDiscount(new PercentDiscount(100))], DiscountLines::NOTHING, 'Sleva 1 % nevyjde ani na haléř.'],
    'procenta z celé nabídky vedle slevy na položku' => [DISCOUNT_LINES_TWO_RATES, [itemDiscount(new AmountDiscount(30000), 'Montáž'), wholeDiscount(new PercentDiscount(1000))], DiscountLines::COMBINED, 'Sleva 10 % a sleva na položku dohromady nejdou: není jasné, jestli se má počítat z ceny před slevou na položku, nebo po ní.'],
    'dvě položky téhož názvu' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Obklad', '5.000', 20000, 'non_payer', null]], [itemDiscount(new PercentDiscount(1000), 'Obklad')], DiscountTarget::AMBIGUOUS, 'V nabídce je víc položek s názvem „Obklad“, takže nejde poznat, ke které sleva patří.'],
]);

it('sleva na položku, která v nabídce není, zmizí; ostatní slevy zůstanou', function () {
    $content = new QuoteContent([new QuoteLine('Obklad', '20.000', Unit::Piece, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05', discounts: [itemDiscount(new PercentDiscount(1000), 'Montáž'), wholeDiscount(new AmountDiscount(50000))]);

    [$rows, $totals, $kept] = CompanyContext::run(Companies::create('Hájek podlahy')->id, fn () => $content->priced());

    expect(array_map(fn (QuoteLine $row) => $row->name, $rows))->toBe(['Obklad', 'Sleva 500 Kč'])
        ->and($totals->payable)->toBe(650000)
        ->and($kept)->toEqual([wholeDiscount(new AmountDiscount(50000))]);
});
