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
 * zaokrouhlení dožene cena jedné položky, takže částka k zaplacení (bez DPH základ) klesne přesně o řečenou slevu. Kde to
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
    'tři položky po 333,33 Kč − 100' => [array_fill(0, 3, ['1.000', 33333, 'non_payer', null]), [], new AmountDiscount(10000), [89999, 0, 89999, [29999, 30000, 30000]]],
    'celá cena' => [AMOUNT_TWO_RATES, [], new AmountDiscount(959000), [0, 0, 0, [0, 0]]],
    'o haléř míň než celá cena' => [[['1.000', 700000, 'non_payer', null]], [], new AmountDiscount(699999), [1, 0, 1, [1]]],
    'hotově, 1 322 − 100, po slevě 1 222,01 zaokrouhlených na 1 222' => [[['3.000', 33333, 'standard', 'standard'], ['1.000', 10001, 'standard', 'reduced']], ['net', PaymentMethod::Cash], new AmountDiscount(10000), [101680, 20521, 122200, [30812, 9244]]],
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
    'haléře by nesla jen položka, která by zdražila' => [[['1.000', 100, 'non_payer', null], ['20.000', 35000, 'non_payer', null]], new AmountDiscount(11), new AmountDiscount(20), 700080],
    'haléře by nesla jen položka, která by šla pod nulu' => [[['1.000', 100, 'non_payer', null], ['20.000', 35000, 'non_payer', null]], new AmountDiscount(700085), new AmountDiscount(700080), 20],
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

it('nabídnutá sleva je vždy na haléř přesná, žádná položka nezdraží a neklesne pod nulu', function () {
    mt_srand(2444);
    $exact = 0;
    foreach (range(1, 40) as $ignored) {
        $lines = array_map(fn () => [sprintf('%d.%03d', mt_rand(1, 40), 100 * mt_rand(0, 9)), mt_rand(100, 90000), 'standard', mt_rand(0, 1) === 1 ? 'standard' : 'reduced'], range(1, mt_rand(1, 4)));
        $revision = amountDiscountRevision($this, $lines, mt_rand(0, 1) === 1 ? 'net' : 'gross');
        $whole = amountDiscounted($this, $revision, new PercentDiscount(0))[2];
        $wanted = new AmountDiscount(100 * mt_rand(1, max(1, intdiv($whole, 200))));
        $reachable = CompanyContext::run($this->company->id, fn () => DiscountedTotals::reachable($revision, $wanted));
        if ($reachable === null) {
            continue;
        }
        [, , $payable, $prices] = amountDiscounted($this, $revision, $reachable);
        expect($whole - $payable)->toBe($reachable->value());
        foreach ($prices as $index => $price) {
            expect($price)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($lines[$index][1]);
        }
        $exact++;
    }

    expect($exact)->toBeGreaterThan(35);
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
