<?php

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

/*
 * Sleva z nabídky v korunách (#2444): výpočet na haléř. Ceny všech položek klesnou ve stejném poměru, haléře ze
 * zaokrouhlení doženou ceny položek, takže částka k zaplacení (bez DPH základ) klesne přesně o řečenou slevu. Kde to
 * ceny za jednotku nedovolí, řekne `reachable()` blízkou slevu, která přesně vyjde. Částky v testu jsou v haléřích.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->job = Jobs::create($this->company, People::create($this->company, 'Jan Novák', '777123456'));
});

/** @param  list<array{string, int, string, ?string}>  $lines  množství, cena za jednotku, režim DPH a kód sazby */
function amountDiscountRevision(object $test, array $lines, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless): QuoteRevision
{
    $content = new QuoteContent(array_map(fn (array $line) => new QuoteLine('Práce', $line[0], Unit::Piece, $line[1], $line[2], $line[3], 'said'), $lines), $basis, '2026-11-05', '2026-12-05', $payment);

    return Quotes::revision($test->company, (string) CompanyActions::run($test->company, new CreateQuote($test->job, $content))->data['quote_id']);
}

/** @return array{0: int, 1: int, 2: int, 3: list<int>} základ, DPH, k zaplacení a ceny za jednotku po slevě */
function amountDiscounted(object $test, QuoteRevision $revision, Discount $discount): array
{
    return CompanyContext::run($test->company->id, function () use ($revision, $discount): array {
        $totals = DiscountedTotals::of($revision, $discount);

        return [$totals->base, $totals->vat, $totals->payable, array_map(fn (QuoteLine $line): int => $line->unitPrice, DiscountedTotals::content($revision, $discount)->lines)];
    });
}

const AMOUNT_TWO_RATES = [['20.000', 35000, 'standard', 'standard'], ['10.000', 10000, 'standard', 'reduced']];

it('sleva v korunách vyjde na haléř přesně', function (array $lines, array $setup, AmountDiscount $discount, array $expected) {
    $revision = amountDiscountRevision($this, $lines, ...$setup);

    expect(amountDiscounted($this, $revision, $discount))->toBe($expected)
        ->and(CompanyContext::run($this->company->id, fn () => DiscountedTotals::reachable($revision, $discount)))->toEqual($discount);
})->with([
    'neplátce, 7 000 − 500' => [[['20.000', 35000, 'non_payer', null]], [], new AmountDiscount(50000), [650000, 0, 650000, [32500]]],
    'přenesená daňová povinnost, 7 000 − 500' => [[['20.000', 35000, 'reverse_charge_92e', null]], [], new AmountDiscount(50000), [650000, 0, 650000, [32500]]],
    'plátce, dvě sazby, 9 590 − 500 s DPH' => [AMOUNT_TWO_RATES, [], new AmountDiscount(50000), [758290, 150710, 909000, [33175, 9479]]],
    'plátce, dvě sazby, základ 8 000 − 500 bez DPH' => [AMOUNT_TWO_RATES, [], new AmountDiscount(50000, beforeVat: true), [750000, 149064, 899064, [32813, 9374]]],
    'plátce, ceny s daní, 8 000 − 500 s DPH' => [AMOUNT_TWO_RATES, ['gross'], new AmountDiscount(50000), [626060, 123940, 750000, [32813, 9374]]],
    'tři položky po 333,33 Kč − 100' => [array_fill(0, 3, ['1.000', 33333, 'non_payer', null]), [], new AmountDiscount(10000), [89999, 0, 89999, [30000, 30000, 29999]]],
    'celá cena' => [AMOUNT_TWO_RATES, [], new AmountDiscount(959000), [0, 0, 0, [0, 0]]],
    'o haléř míň než celá cena' => [[['1.000', 700000, 'non_payer', null]], [], new AmountDiscount(699999), [1, 0, 1, [1]]],
    'hotově, 1 322 − 100, po slevě 1 222,01 zaokrouhlených na 1 222' => [[['3.000', 33333, 'standard', 'standard'], ['1.000', 10001, 'standard', 'reduced']], ['net', PaymentMethod::Cash], new AmountDiscount(10000), [101680, 20521, 122200, [30812, 9244]]],
    // Jedna položka haléře neunese, víc jich dohromady ano (review #2484 S2).
    'plátce, 29 × 250 ve 12 % a 16 × 120 ve 21 %, − 100' => [[['29.000', 25000, 'standard', 'reduced'], ['16.000', 12000, 'standard', 'standard']], [], new AmountDiscount(10000), [908237, 126083, 1034320, [24769, 11871]]],
    'přenesená povinnost a 21 % vedle sebe, − 500' => [[['20.000', 35000, 'reverse_charge_92e', null], ['10.000', 10000, 'standard', 'standard']], [], new AmountDiscount(50000), [751270, 19730, 771000, [32866, 9395]]],
    'plátce, dvě sazby, 9 590 − 250 s DPH' => [AMOUNT_TWO_RATES, [], new AmountDiscount(25000), [779130, 154870, 934000, [34097, 9719]]],
    'neplátce, 40 × 350 a 39 × 100, − 100' => [[['40.000', 35000, 'non_payer', null], ['39.000', 10000, 'non_payer', null]], [], new AmountDiscount(10000), [1780000, 0, 1780000, [34789, 9960]]],
    'položka za 0 Kč zůstane zdarma' => [[['1.000', 0, 'non_payer', null], ['1.000', 100000, 'non_payer', null]], [], new AmountDiscount(3333), [96667, 0, 96667, [0, 96667]]],
]);

it('částku, kterou ceny za jednotku nedovolí, nahradí blízká, která vyjde', function (array $lines, AmountDiscount $discount, AmountDiscount $reachable, int $payable) {
    $revision = amountDiscountRevision($this, $lines);
    $found = CompanyContext::run($this->company->id, fn () => DiscountedTotals::reachable($revision, $discount));

    expect($found)->toEqual($reachable)
        ->and(amountDiscounted($this, $revision, $found)[2])->toBe($payable);
})->with([
    // 20 m² umí jen násobky 20 haléřů: 333,40 je blíž než 333,20.
    'neplátce, 333,33' => [[['20.000', 35000, 'non_payer', null]], new AmountDiscount(33333), new AmountDiscount(33340), 666660],
    // 23 m²: 7 549,98 (326 a pár haléřů) proti chtěným 7 550.
    'neplátce, 23 m²' => [[['23.000', 35000, 'non_payer', null]], new AmountDiscount(50000), new AmountDiscount(50002), 754998],
    // 10 kusů umí jen násobky 10 haléřů, 5 haléřů je přesně mezi: vyhraje levnější cena.
    // Nejbližší sleva může být i menší než řečená.
    'neplátce, 3 × 350 − 100' => [[['3.000', 35000, 'non_payer', null]], new AmountDiscount(10000), new AmountDiscount(9999), 95001],
    'plátce, 20 × 350 − 500' => [[['20.000', 35000, 'standard', 'standard']], new AmountDiscount(50000), new AmountDiscount(49997), 797003],
    // 7 a 5 kusů: 11 haléřů by vyšlo jen se zdražením jedné položky (7 × 3 − 5 × 2), 10 a 12 bez něj.
    'přesně by to vyšlo jen se zdražením položky' => [[['7.000', 35000, 'non_payer', null], ['5.000', 10000, 'non_payer', null]], new AmountDiscount(11), new AmountDiscount(12), 294988],
    'přesně by to vyšlo jen s cenou pod nulou' => [[['7.000', 35000, 'non_payer', null], ['5.000', 10000, 'non_payer', null]], new AmountDiscount(294989), new AmountDiscount(294990), 10],
    'stejně daleko: levnější pro zákazníka' => [[['10.000', 10000, 'non_payer', null]], new AmountDiscount(10005), new AmountDiscount(10010), 89990],
]);

it('sleva menší, než ceny za jednotku umí, žádnou blízkou nemá', function () {
    $revision = amountDiscountRevision($this, [['1000.000', 1000, 'non_payer', null]]);

    expect(CompanyContext::run($this->company->id, fn () => DiscountedTotals::reachable($revision, new AmountDiscount(1))))->toBeNull();
});

it('sleva větší než cena se odmítne', function (AmountDiscount $discount) {
    $revision = amountDiscountRevision($this, AMOUNT_TWO_RATES);

    expect(fn () => amountDiscounted($this, $revision, $discount))->toThrow(Rejection::class);
})->with(['s DPH' => new AmountDiscount(959001), 'bez DPH' => new AmountDiscount(800001, beforeVat: true)]);

it('náhodná nabídka: sleva se vždy najde, vyjde na haléř, položky dají dohromady celek a žádná nezdraží', function (string $basis, string $mode, PaymentMethod $payment, bool $beforeVat) {
    mt_srand(2444);
    foreach (range(1, 40) as $round) {
        $lines = array_map(fn () => [sprintf('%d.%03d', mt_rand(1, 40), $round % 2 === 0 ? 100 * mt_rand(0, 9) : 0), mt_rand(5, 2500) * 1000, $mode, $mode === 'standard' ? ['standard', 'reduced'][mt_rand(0, 1)] : null], range(1, mt_rand(1, 5)));
        $lines[] = ['1.000', 0, $lines[0][2], $lines[0][3]];
        $revision = amountDiscountRevision($this, $lines, $basis, $payment);
        [$whole, $wanted, $found] = CompanyContext::run($this->company->id, function () use ($revision, $beforeVat): array {
            $whole = DiscountedTotals::undiscounted($revision);
            $wanted = new AmountDiscount(100 * mt_rand(1, intdiv($whole->base, 200)), $beforeVat);

            return [$whole, $wanted, DiscountedTotals::reachable($revision, $wanted)];
        });
        $lowered = CompanyContext::run($this->company->id, fn () => DiscountedTotals::content($revision, $found)->totals());
        $prices = amountDiscounted($this, $revision, $found)[3];

        expect($wanted->price($whole) - $wanted->price($lowered))->toBe($found->value())
            // Odchylka je vždy menší než haléř ceny u jediné, nejjemnější položky.
            ->and(abs($found->value() - $wanted->value()))->toBeLessThanOrEqual((int) ceil(min(array_map(fn (array $line): float => (float) $line[0], array_slice($lines, 0, -1))) * 1.21 / 2) + 1)
            ->and($lowered->total)->toBe(array_sum(array_column($lowered->lines, 'total')))
            ->and($lowered->base + $lowered->vat)->toBe($lowered->total)
            ->and(end($prices))->toBe(0);
        foreach ($prices as $index => $price) {
            expect($price)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($lines[$index][1]);
        }
    }
})->with([
    'neplátce' => ['net', 'non_payer', PaymentMethod::Cashless, false],
    'plátce, sleva s DPH' => ['net', 'standard', PaymentMethod::Cashless, false],
    'plátce, sleva bez DPH' => ['net', 'standard', PaymentMethod::Cashless, true],
    'plátce, ceny s DPH' => ['gross', 'standard', PaymentMethod::Cashless, false],
    'plátce, hotově' => ['net', 'standard', PaymentMethod::Cash, false],
]);

it('náhodná nabídka neplátce: když přesné rozdělení mezi položky existuje, najde se', function () {
    mt_srand(2484);
    foreach (range(1, 80) as $ignored) {
        $quantities = array_map(fn () => mt_rand(1, 40), range(1, mt_rand(1, 4)));
        $revision = amountDiscountRevision($this, array_map(fn (int $quantity) => ["{$quantity}.000", mt_rand(50, 2500) * 100, 'non_payer', null], $quantities));
        $wanted = new AmountDiscount(100 * mt_rand(1, 40));
        $found = CompanyContext::run($this->company->id, fn () => DiscountedTotals::reachable($revision, $wanted));
        // Hrubou silou: které slevy jde složit z haléřů u jednotlivých položek, aniž by některá zdražila.
        $possible = [true];
        foreach (range(1, $wanted->value()) as $discount) {
            $possible[$discount] = array_any($quantities, fn (int $quantity): bool => $possible[$discount - $quantity] ?? false);
        }

        expect($found == $wanted)->toBe($possible[$wanted->value()], json_encode([$quantities, $wanted->value()], JSON_THROW_ON_ERROR));
    }
});

it('sleva z uložených polí je právě jedna a v mezích', function (array $data, ?Discount $discount) {
    expect(Discounts::of($data))->toEqual($discount);
})->with([
    'procenta' => [['discount_bp' => 1000], new PercentDiscount(1000)],
    'celá cena v procentech' => [['discount_bp' => 10000], new PercentDiscount(10000)],
    'koruny' => [['discount_amount' => 50000, 'discount_bp' => null], new AmountDiscount(50000)],
    'obojí' => [['discount_bp' => 1000, 'discount_amount' => 50000], null],
    'procenta nula vedle korun' => [['discount_bp' => 0, 'discount_amount' => 50000], null],
    'nic' => [[], null],
    'nula' => [['discount_bp' => 0, 'discount_amount' => 0], null],
    'přes sto procent' => [['discount_bp' => 10001], null],
    'záporná částka' => [['discount_amount' => -1], null],
]);
