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
 * | 10 % na obklad a 5 % z celé nabídky | −700; −315 (21 %), −50 (12 %) | 6 935 + 1 370,85 = 8 305,85 |
 * | 300 Kč s DPH na montáž a 10 % z celé nabídky | −267,86; −700 (21 %), −73,21 (12 %) | 6 958,93 + 1 402,07 = 8 361 |
 * | plátce jen v přenesené daňové povinnosti (7 000), 500 Kč | −500 („Sleva 500 Kč“, bez „s DPH“) | 6 500 + 0 = 6 500 |
 * | sleva v korunách s DPH, přes 1 000 kombinací cen, množství, sazeb a částek, samotná i za slevou na položku | zákazník zaplatí míň aspoň o řečenou částku a nejvýš o haléř na sazbu navíc |
 * | sleva větší než cena, sleva pod haléř | nezapíše se nic |
 * | položka slevy v nabídce není | sleva zmizí s ní |
 *
 * Řádky slevy rozdělené mezi víc sazeb mají sazbu v názvu („Sleva 500 Kč s DPH (21 %)“). Položku sleva drží klíčem
 * řádku: přejmenování, vložení jiné položky ani změna pořadí ji nezmění.
 */

uses(CleanDatabase::class);

const DISCOUNT_LINES_TWO_RATES = [['Obklad', '20.000', 35000, 'standard', 'standard'], ['Montáž', '10.000', 10000, 'standard', 'reduced']];
const DISCOUNT_LINES_NON_PAYER = [['Obklad', '20.000', 35000, 'non_payer', null]];

/**
 * Řádky nabídky `[název, cena za řádek, kód sazby]` a `[základ, DPH, k zaplacení]` po slevách.
 *
 * @param  list<array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5?: int}>  $lines  název, množství, cena za jednotku, režim DPH, kód sazby
 *                                                                                            a klíč řádku (jinak pořadí od 1)
 * @param  list<AppliedDiscount>  $discounts
 * @return array{0: list<array{string, int, ?string}>, 1: array{int, int, int}}
 */
function discountLinesPriced(array $lines, array $discounts, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless): array
{
    $content = new QuoteContent(array_map(fn (array $line, int $index) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said', key: $line[5] ?? $index + 1), $lines, array_keys($lines)), $basis, '2026-11-05', '2026-12-05', $payment, $discounts);
    [$rows, $totals] = CompanyContext::run(Companies::create('Hájek podlahy')->id, fn () => $content->priced());

    return [
        array_map(fn (QuoteLine $row) => [$row->name, $row->unitPrice, $row->vatCode], array_values(array_filter($rows, fn (QuoteLine $row) => $row->origin === QuoteLine::DISCOUNT))),
        [$totals->base, $totals->vat, $totals->payable],
    ];
}

/**
 * Názvy řádků nabídky v pořadí, i s řádky slev.
 *
 * @param  list<array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5?: int}>  $lines
 * @param  list<AppliedDiscount>  $discounts
 * @return list<string>
 */
function discountLinesOrder(array $lines, array $discounts, string $basis = 'net'): array
{
    $content = new QuoteContent(array_map(fn (array $line, int $index) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said', key: $line[5] ?? $index + 1), $lines, array_keys($lines)), $basis, '2026-11-05', '2026-12-05', discounts: $discounts);

    return CompanyContext::run(Companies::create('Novák obklady')->id, fn () => array_map(fn (QuoteLine $row) => $row->name, $content->priced()[0]));
}

function wholeDiscount(Discount $discount): AppliedDiscount
{
    return new AppliedDiscount($discount, new WholeQuote);
}

/** Sleva na položku s klíčem řádku `$item`; v tabulkách je obklad 1 a montáž 2. */
function itemDiscount(Discount $discount, int $item): AppliedDiscount
{
    return new AppliedDiscount($discount, new QuoteItem($item));
}

it('sleva z celé nabídky je řádek na konci, u víc sazeb řádek na každou', function (array $lines, array $setup, Discount $discount, array $rows, array $totals) {
    expect(discountLinesPriced($lines, [wholeDiscount($discount)], ...$setup))->toBe([$rows, $totals]);
})->with([
    'neplátce, 500 Kč' => [DISCOUNT_LINES_NON_PAYER, [], new AmountDiscount(50000), [['Sleva 500 Kč', -50000, null]], [650000, 0, 650000]],
    'neplátce, 10 %' => [DISCOUNT_LINES_NON_PAYER, [], new PercentDiscount(1000), [['Sleva 10 %', -70000, null]], [630000, 0, 630000]],
    'plátce 21 %, 500 Kč s DPH' => [[['Obklad', '20.000', 35000, 'standard', 'standard']], [], new AmountDiscount(50000), [['Sleva 500 Kč s DPH', -41322, 'standard']], [658678, 138322, 797000]],
    'plátce 21 % a 12 %, 500 Kč s DPH' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(50000), [['Sleva 500 Kč s DPH (21 %)', -36497, 'standard'], ['Sleva 500 Kč s DPH (12 %)', -5213, 'reduced']], [758290, 150710, 909000]],
    'plátce 21 % a 12 %, 500 Kč bez DPH' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(50000, beforeVat: true), [['Sleva 500 Kč bez DPH (21 %)', -43750, 'standard'], ['Sleva 500 Kč bez DPH (12 %)', -6250, 'reduced']], [750000, 149063, 899063]],
    'plátce 21 % a 12 %, 10 %' => [DISCOUNT_LINES_TWO_RATES, [], new PercentDiscount(1000), [['Sleva 10 % (21 %)', -70000, 'standard'], ['Sleva 10 % (12 %)', -10000, 'reduced']], [720000, 143100, 863100]],
    'plátce 21 % a 12 %, 7,5 %' => [DISCOUNT_LINES_TWO_RATES, [], new PercentDiscount(750), [['Sleva 7,5 % (21 %)', -52500, 'standard'], ['Sleva 7,5 % (12 %)', -7500, 'reduced']], [740000, 147075, 887075]],
    'plátce 21 % a 12 %, 250 Kč s DPH' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(25000), [['Sleva 250 Kč s DPH (21 %)', -18248, 'standard'], ['Sleva 250 Kč s DPH (12 %)', -2607, 'reduced']], [779145, 154855, 934000]],
    'přenesená povinnost a 21 %, 500 Kč s DPH' => [[['Obklad', '20.000', 35000, 'reverse_charge_92e', null], ['Montáž', '10.000', 10000, 'standard', 'standard']], [], new AmountDiscount(50000), [['Sleva 500 Kč s DPH (přenesená daňová povinnost)', -42631, null], ['Sleva 500 Kč s DPH (21 %)', -6090, 'standard']], [751279, 19721, 771000]],
    'ceny s daní, 500 Kč s DPH' => [DISCOUNT_LINES_TWO_RATES, ['gross'], new AmountDiscount(50000), [['Sleva 500 Kč s DPH (21 %)', -43750, 'standard'], ['Sleva 500 Kč s DPH (12 %)', -6250, 'reduced']], [626060, 123940, 750000]],
    'ceny s daní, 500 Kč bez DPH' => [DISCOUNT_LINES_TWO_RATES, ['gross'], new AmountDiscount(50000, beforeVat: true), [['Sleva 500 Kč bez DPH (21 %)', -52412, 'standard'], ['Sleva 500 Kč bez DPH (12 %)', -7487, 'reduced']], [617798, 122303, 740101]],
    // 100 Kč s DPH je 82,6446 Kč bez DPH: řádek −82,65 Kč, zákazník zaplatí o haléř míň a nic se nedohání.
    'plátce 21 %, 100 Kč s DPH z 1 210 Kč' => [[['Montáž', '1.000', 100000, 'standard', 'standard']], [], new AmountDiscount(10000), [['Sleva 100 Kč s DPH', -8265, 'standard']], [91735, 19264, 110999]],
    'celá cena' => [DISCOUNT_LINES_TWO_RATES, [], new AmountDiscount(959000), [['Sleva 9 590 Kč s DPH (21 %)', -700000, 'standard'], ['Sleva 9 590 Kč s DPH (12 %)', -100000, 'reduced']], [0, 0, 0]],
    'hotově, 100 Kč s DPH z 1 322 Kč' => [[['Obklad', '3.000', 33333, 'standard', 'standard'], ['Montáž', '1.000', 10001, 'standard', 'reduced']], ['net', PaymentMethod::Cash], new AmountDiscount(10000), [['Sleva 100 Kč s DPH (21 %)', -7564, 'standard'], ['Sleva 100 Kč s DPH (12 %)', -756, 'reduced']], [101680, 20520, 122200]],
    'tři položky po 333,33 Kč, 100 Kč' => [array_map(fn (int $i) => ["Montáž {$i}", '1.000', 33333, 'non_payer', null], [1, 2, 3]), [], new AmountDiscount(10000), [['Sleva 100 Kč', -10000, null]], [89999, 0, 89999]],
    'tři položky po 333,33 Kč, 10 %' => [array_map(fn (int $i) => ["Montáž {$i}", '1.000', 33333, 'non_payer', null], [1, 2, 3]), [], new PercentDiscount(1000), [['Sleva 10 %', -10000, null]], [89999, 0, 89999]],
    '29 × 250 ve 12 % a 16 × 120 ve 21 %, 100 Kč s DPH' => [[['Obklad', '29.000', 25000, 'standard', 'reduced'], ['Montáž', '16.000', 12000, 'standard', 'standard']], [], new AmountDiscount(10000), [['Sleva 100 Kč s DPH (12 %)', -6942, 'reduced'], ['Sleva 100 Kč s DPH (21 %)', -1839, 'standard']], [908219, 126101, 1034320]],
]);

it('sleva na položku je řádek hned pod ní a počítá se jen z ní', function (array $lines, array $setup, AppliedDiscount $discount, array $names, array $rows, array $totals) {
    expect(discountLinesOrder($lines, [$discount], $setup[0] ?? 'net'))->toBe($names)
        ->and(discountLinesPriced($lines, [$discount], ...$setup))->toBe([$rows, $totals]);
})->with([
    '10 % na obklad' => [DISCOUNT_LINES_TWO_RATES, [], itemDiscount(new PercentDiscount(1000), 1), ['Obklad', 'Sleva 10 % – Obklad', 'Montáž'], [['Sleva 10 % – Obklad', -70000, 'standard']], [730000, 144300, 874300]],
    '300 Kč s DPH na montáž' => [DISCOUNT_LINES_TWO_RATES, [], itemDiscount(new AmountDiscount(30000), 2), ['Obklad', 'Montáž', 'Sleva 300 Kč s DPH – Montáž'], [['Sleva 300 Kč s DPH – Montáž', -26786, 'reduced']], [773214, 155786, 929000]],
    'neplátce, 300 Kč na montáž' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [], itemDiscount(new AmountDiscount(30000), 2), ['Obklad', 'Montáž', 'Sleva 300 Kč – Montáž'], [['Sleva 300 Kč – Montáž', -30000, null]], [770000, 0, 770000]],
    // Obě položky jsou v jedné skupině rekapitulace: procenta se přesto počítají jen z obkladu.
    'neplátce, 10 % na obklad' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [], itemDiscount(new PercentDiscount(1000), 1), ['Obklad', 'Sleva 10 % – Obklad', 'Montáž'], [['Sleva 10 % – Obklad', -70000, null]], [730000, 0, 730000]],
    'celá cena položky' => [DISCOUNT_LINES_TWO_RATES, [], itemDiscount(new AmountDiscount(112000), 2), ['Obklad', 'Montáž', 'Sleva 1 120 Kč s DPH – Montáž'], [['Sleva 1 120 Kč s DPH – Montáž', -100000, 'reduced']], [700000, 147000, 847000]],
    // Dvě položky v téže sazbě: sleva se počítá jen z ceny té druhé (1 210 Kč s DPH).
    'dvě položky v téže sazbě, 300 Kč s DPH z druhé' => [[['Obklad', '20.000', 35000, 'standard', 'standard'], ['Montáž', '1.000', 100000, 'standard', 'standard']], [], itemDiscount(new AmountDiscount(30000), 2), ['Obklad', 'Montáž', 'Sleva 300 Kč s DPH – Montáž'], [['Sleva 300 Kč s DPH – Montáž', -24793, 'standard']], [775207, 162793, 938000]],
    'ceny s daní, 10 % na montáž' => [DISCOUNT_LINES_TWO_RATES, ['gross'], itemDiscount(new PercentDiscount(1000), 2), ['Obklad', 'Montáž', 'Sleva 10 % – Montáž'], [['Sleva 10 % – Montáž', -10000, 'reduced']], [658869, 131131, 790000]],
]);

it('víc slev: každá se počítá z ceny, jak po předchozích zůstala, sleva na položku první', function (array $lines, array $discounts, array $rows, array $totals) {
    expect(discountLinesPriced($lines, $discounts))->toBe([$rows, $totals]);
})->with([
    // Obklad po slevě 6 300 Kč, nabídka 8 743 Kč s DPH; 500 Kč s DPH se dělí 7 623 : 1 120.
    'sleva v korunách z celé nabídky řečená dřív než 10 % na obklad' => [DISCOUNT_LINES_TWO_RATES, [wholeDiscount(new AmountDiscount(50000)), itemDiscount(new PercentDiscount(1000), 1)], [['Sleva 10 % – Obklad', -70000, 'standard'], ['Sleva 500 Kč s DPH (21 %)', -36029, 'standard'], ['Sleva 500 Kč s DPH (12 %)', -5719, 'reduced']], [688252, 136048, 824300]],
    'dvě slevy z celé nabídky v korunách' => [DISCOUNT_LINES_NON_PAYER, [wholeDiscount(new AmountDiscount(50000)), wholeDiscount(new AmountDiscount(100000))], [['Sleva 500 Kč', -50000, null], ['Sleva 1 000 Kč', -100000, null]], [550000, 0, 550000]],
    // Procenta z celé nabídky se počítají z ceny po slevě na položku (zakladatel 27. 12. 2026): 5 % z 6 300 a z 1 000.
    '10 % na obklad a 5 % z celé nabídky' => [DISCOUNT_LINES_TWO_RATES, [itemDiscount(new PercentDiscount(1000), 1), wholeDiscount(new PercentDiscount(500))], [['Sleva 10 % – Obklad', -70000, 'standard'], ['Sleva 5 % (21 %)', -31500, 'standard'], ['Sleva 5 % (12 %)', -5000, 'reduced']], [693500, 137085, 830585]],
    // Montáž po slevě 732,14 Kč bez DPH; 10 % ze 7 732,14 je 773,21 a dělí se 7 000 : 732,14.
    '300 Kč s DPH na montáž a 10 % z celé nabídky' => [DISCOUNT_LINES_TWO_RATES, [itemDiscount(new AmountDiscount(30000), 2), wholeDiscount(new PercentDiscount(1000))], [['Sleva 300 Kč s DPH – Montáž', -26786, 'reduced'], ['Sleva 10 % (21 %)', -70000, 'standard'], ['Sleva 10 % (12 %)', -7321, 'reduced']], [695893, 140207, 836100]],
    'neplátce, 10 % na obklad a 5 % z celé nabídky' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [itemDiscount(new PercentDiscount(1000), 1), wholeDiscount(new PercentDiscount(500))], [['Sleva 10 % – Obklad', -70000, null], ['Sleva 5 %', -36500, null]], [693500, 0, 693500]],
    'koruny a pak procenta z celé nabídky' => [DISCOUNT_LINES_NON_PAYER, [wholeDiscount(new AmountDiscount(50000)), wholeDiscount(new PercentDiscount(1000))], [['Sleva 500 Kč', -50000, null], ['Sleva 10 %', -65000, null]], [585000, 0, 585000]],
]);

it('sleva, která nevyjde, se nezapíše vůbec', function (array $lines, array $discounts, string $code, string $reason) {
    expect(fn () => discountLinesPriced($lines, $discounts))->toThrow(function (Rejection $rejection) use ($code, $reason) {
        expect([$rejection->reasonCode, $rejection->getMessage()])->toBe([$code, $reason]);
    });
})->with([
    'větší než cena nabídky' => [DISCOUNT_LINES_NON_PAYER, [wholeDiscount(new AmountDiscount(700001))], Discount::OVER_PRICE, 'Sleva 7 000,01 Kč je větší než cena 7 000 Kč, ze které se odečítá.'],
    'větší než cena položky' => [DISCOUNT_LINES_TWO_RATES, [itemDiscount(new AmountDiscount(112001), 2)], Discount::OVER_PRICE, 'Sleva 1 120,01 Kč na položku „Montáž“ je větší než cena 1 120 Kč, ze které se odečítá.'],
    'větší než cena položky, i když nabídka na ni stačí' => [[['Obklad', '20.000', 35000, 'non_payer', null], ['Montáž', '10.000', 10000, 'non_payer', null]], [itemDiscount(new AmountDiscount(100001), 2)], Discount::OVER_PRICE, 'Sleva 1 000,01 Kč na položku „Montáž“ je větší než cena 1 000 Kč, ze které se odečítá.'],
    'větší než cena po slevě na položku' => [DISCOUNT_LINES_NON_PAYER, [itemDiscount(new PercentDiscount(5000), 1), wholeDiscount(new AmountDiscount(350001))], Discount::OVER_PRICE, 'Sleva 3 500,01 Kč je větší než cena 3 500 Kč, ze které se odečítá.'],
    'procenta pod haléř' => [[['Hmoždinka', '1.000', 40, 'non_payer', null]], [wholeDiscount(new PercentDiscount(100))], DiscountLines::NOTHING, 'Sleva 1 % nevyjde ani na haléř.'],
]);

it('plátce jen v přenesené daňové povinnosti: DPH v nabídce není, takže řádek slevy nemá „s DPH“', function () {
    [$rows, $totals] = discountLinesPriced([['Obklad', '20.000', 35000, 'reverse_charge_92e', null]], [wholeDiscount(new AmountDiscount(50000))]);

    expect($rows)->toBe([['Sleva 500 Kč', -50000, null]])
        ->and($totals)->toBe([650000, 0, 650000]);
});

it('sleva v korunách s DPH: zákazník zaplatí míň aspoň o řečenou částku a nejvýš o haléř na sazbu navíc', function (string $basis) {
    // Bez hotovostního zaokrouhlení (to je až za tím a je v korunách). Částky schválně nedělitelné sazbou.
    $worst = CompanyContext::run(Companies::create('Hájek podlahy')->id, function () use ($basis): array {
        $worst = [0, 0];
        foreach ([[33333, 12345], [35000, 10000], [9999, 77777], [121, 113], [100001, 3]] as [$first, $second]) {
            foreach ([['3.000', '0.750'], ['1.000', '7.000'], ['20.000', '10.000']] as [$many, $few]) {
                // Přenesená daňová povinnost ceny s daní nemá.
                $mixed = $basis === 'net' ? [[['reverse_charge_92e', null], ['standard', 'standard']]] : [];
                foreach ([[['standard', 'standard'], ['standard', 'reduced']], [['standard', 'standard'], ['standard', 'standard']], ...$mixed] as [$one, $other]) {
                    $content = new QuoteContent([new QuoteLine('A', $many, Unit::Piece, $first, $one[0], $one[1], 'said', key: 1), new QuoteLine('B', $few, Unit::Piece, $second, $other[0], $other[1], 'said', key: 2)], $basis, '2026-11-05', '2026-12-05');
                    // Samotná sleva i sleva za dřívější slevou na položku: platí proti ceně, která před ní byla.
                    foreach ([$content, $content->withDiscount(itemDiscount(new PercentDiscount(1500), 1))] as $earlier) {
                        $before = $earlier->totals()->payable;
                        $given = count($earlier->discounts ?? []);
                        foreach ([1, 99, 100, 333, 9999, 12345, 50000] as $said) {
                            if ($said >= $before) {
                                continue;
                            }
                            [$rows, $totals] = $earlier->withDiscount(wholeDiscount(new AmountDiscount($said)))->priced();
                            $over = $before - $totals->payable - $said;
                            $rates = count(array_filter($rows, fn (QuoteLine $row) => $row->origin === QuoteLine::DISCOUNT)) - $given;
                            $worst = [min($worst[0], $over), max($worst[1], $over - $rates)];
                        }
                    }
                }
            }
        }

        return $worst;
    });

    // [nejmenší rozdíl proti řečené slevě, největší překročení haléře na sazbu]: nikdy míň, nikdy o víc.
    expect($worst)->toBe([0, 0]);
})->with(['ceny bez daně' => ['net'], 'ceny s daní' => ['gross']]);

it('sleva drží položku jejím klíčem řádku, ne názvem ani místem', function (array $lines, int $key, array $names, int $payable) {
    $discount = itemDiscount(new PercentDiscount(1000), $key);

    expect(discountLinesOrder($lines, [$discount]))->toBe($names)
        ->and(discountLinesPriced($lines, [$discount])[1][2])->toBe($payable);
})->with([
    'přejmenovaná položka' => [[['Dlažba', '20.000', 35000, 'non_payer', null, 1], ['Montáž', '10.000', 10000, 'non_payer', null, 2]], 1, ['Dlažba', 'Sleva 10 % – Dlažba', 'Montáž'], 730000],
    'dvě položky téhož názvu, sleva na druhé' => [[['Obklad', '20.000', 35000, 'non_payer', null, 1], ['Obklad', '5.000', 20000, 'non_payer', null, 2]], 2, ['Obklad', 'Obklad', 'Sleva 10 % – Obklad'], 790000],
    'položka vložená doprostřed' => [[['Obklad', '20.000', 35000, 'non_payer', null, 1], ['Lišty', '1.000', 50000, 'non_payer', null, 3], ['Montáž', '10.000', 10000, 'non_payer', null, 2]], 2, ['Obklad', 'Lišty', 'Montáž', 'Sleva 10 % – Montáž'], 840000],
    'změněné pořadí' => [[['Montáž', '10.000', 10000, 'non_payer', null, 2], ['Obklad', '20.000', 35000, 'non_payer', null, 1]], 2, ['Montáž', 'Sleva 10 % – Montáž', 'Obklad'], 790000],
    'položka před ní smazaná' => [[['Montáž', '10.000', 10000, 'non_payer', null, 2]], 2, ['Montáž', 'Sleva 10 % – Montáž'], 90000],
]);

it('sleva na položku, která v nabídce není, zmizí; ostatní slevy zůstanou', function () {
    $content = new QuoteContent([new QuoteLine('Obklad', '20.000', Unit::Piece, 35000, 'non_payer', null, 'said', key: 1)], 'net', '2026-11-05', '2026-12-05', discounts: [itemDiscount(new PercentDiscount(1000), 2), wholeDiscount(new AmountDiscount(50000))]);

    [$rows, $totals, $kept] = CompanyContext::run(Companies::create('Hájek podlahy')->id, fn () => $content->priced());

    expect(array_map(fn (QuoteLine $row) => $row->name, $rows))->toBe(['Obklad', 'Sleva 500 Kč'])
        ->and($totals->payable)->toBe(650000)
        ->and($kept)->toEqual([wholeDiscount(new AmountDiscount(50000))]);
});
