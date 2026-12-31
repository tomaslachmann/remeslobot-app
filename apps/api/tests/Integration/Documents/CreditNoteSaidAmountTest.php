<?php

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenTotals;

uses(CleanDatabase::class);

/*
 * Řečená částka dobropisu je to, co zákazník dostane, i u faktury bez slevy (#2563, zakladatel 31. 12. 2026: „500 Kč
 * včetně DPH“). Faktury plátce s cenami bez DPH; s cenami s DPH a se slevou `InvoiceDiscountTest`.
 *
 * | Řekne | Dobropis |
 * |---|---|
 * | 500 Kč, ceny bez DPH, 21 % | 413,22 + 86,78 = 500,00 |
 * | 500 Kč, 12 % | 446,43 + 53,57 = 500,00 |
 * | částka, kterou žádný základ nedá | základ a DPH o haléř jinou, celkem přesně |
 * | 500 bez DPH | 500,00 + 105,00 = 605,00 |
 * | všechno za položku po dřívější částce | zbytek s DPH; dobropisy dají fakturu |
 */

/** Faktura plátce s cenami bez DPH: položky `[cena, kód sazby]` paušálem. */
function saidAmountInvoice(array $lines): array
{
    return [...GoldenTotals::all()['payer-net']['input'], 'lines' => array_map(fn (array $line): array => [
        ...CreditNotes::INVOICE['lines'][0], 'unit_price' => $line[0], 'vat_mode' => 'standard', 'vat_code' => $line[1],
    ], $lines)];
}

it('ceny bez DPH: zákazník dostane přesně řečenou částku, bez DPH jen výslovně', function (array $lines, array $correction, array $totals) {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, saidAmountInvoice($lines));

    $result = CreditNotes::issue($company, $invoice, [$correction], $totals[2]);

    expect($result->reason)->toBeNull();
    $credit = DocumentDrafts::load($company, (string) $result->data['document_id'])->totals;
    expect([$credit['base'], $credit['vat'], $credit['total']])->toBe($totals)
        ->and([$credit['lines'][0]['base'], $credit['lines'][0]['vat'], $credit['lines'][0]['total']])->toBe($totals);
})->with([
    '„500 Kč“, 21 %' => [[[700000, 'standard']], CreditNotes::amount(1, 50000), [-41322, -8678, -50000]],
    '„500 Kč“, 12 % na faktuře se dvěma sazbami' => [[[700000, 'standard'], [100000, 'reduced']], CreditNotes::amount(2, 50000), [-44643, -5357, -50000]],
    '„500 bez DPH“' => [[[700000, 'standard']], CreditNotes::amountWithoutVat(1, 50000), [-50000, -10500, -60500]],
    '5 haléřů' => [[[700000, 'standard']], CreditNotes::amount(1, 5), [-4, -1, -5]],
    'haléř' => [[[700000, 'standard']], CreditNotes::amount(1, 1), [-1, 0, -1]],
]);

it('každá částka od haléře po deset korun se vrátí přesně a zbytek po ní dorovná fakturu', function () {
    $company = Companies::create('Hájek');
    $wrong = [];
    foreach ([700000, 700001, 700002, 700003, 700004] as $price) {
        $invoice = DocumentDrafts::load($company, CreditNotes::invoice($company, saidAmountInvoice([[$price, 'standard'], [100003, 'reduced']])));
        $day = $company->today();
        foreach (range(1, 1000) as $said) {
            $totals = CompanyContext::run($company->id, fn () => CreditNoteContent::of($invoice, [CreditNotes::amount(1, $said)], CreditNotes::REASON, 14, $day))->totals;
            if ($totals->total !== -$said || $totals->base >= 0 || $totals->vat > 0 || abs($totals->vat + $said * 21 / 121) > 2) {
                $wrong[] = [$price, $said, $totals->base, $totals->vat];
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('víc řečených částek po sobě: haléř DPH, který vzorec nedá, se přenese a poslední dobropis dá fakturu přesně', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, saidAmountInvoice([[700003, 'standard'], [100003, 'reduced']]));
    $whole = DocumentDrafts::load($company, $invoice)->totals;
    $sum = ['base' => 0, 'vat' => 0, 'total' => 0];
    $credit = function (array $corrections, int $payable) use ($company, $invoice, &$sum): void {
        $result = CreditNotes::issue($company, $invoice, $corrections, $payable);
        expect($result->reason)->toBeNull();
        $totals = DocumentDrafts::load($company, (string) $result->data['document_id'])->totals;
        foreach (array_keys($sum) as $field) {
            $sum[$field] += $totals[$field];
        }
    };
    $returnable = fn (): array => array_column(CompanyContext::run($company->id, fn () => CreditNoteContent::remaining(DocumentDrafts::load($company, $invoice))), 'returnable');

    foreach ([12345, 6789, 3, 2, 99999, 7, 1] as $said) {
        $credit([CreditNotes::amount(1, $said)], -$said);
    }
    $credit([CreditNotes::amount(2, 1234), CreditNotes::amount(1, 4321)], -5555);
    [$first, $second] = $returnable();
    $over = CreditNotes::issue($company, $invoice, [CreditNotes::amount(1, $first + 1)], -$first - 1);
    $credit([CreditNotes::amount(1, $first), CreditNotes::amount(2, $second)], -$first - $second);

    expect([$over->rejectionCode(''), $over->reason])->toBe(['credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími opravil víc, než je na položce faktury.'])
        ->and($first)->toBe(847004 - 12345 - 6789 - 3 - 2 - 99999 - 7 - 1 - 4321)
        ->and($sum)->toBe(['base' => -$whole['base'], 'vat' => -$whole['vat'], 'total' => -$whole['total']])
        ->and($returnable())->toBe([0, 0]);
});

it('po řečené částce jde zbytek položky vrátit i množstvím s jinou položkou téže sazby a haléř nezůstane', function () {
    $company = Companies::create('Hájek');
    $input = saidAmountInvoice([[700003, 'standard'], [50001, 'standard']]);
    $invoice = CreditNotes::invoice($company, $input);
    $payables = [];
    foreach ([[CreditNotes::amount(1, 3)], [CreditNotes::quantity(2, '1')]] as $corrections) {
        $payable = CompanyContext::run($company->id, fn () => CreditNoteContent::of(DocumentDrafts::load($company, $invoice), $corrections, CreditNotes::REASON, 14, $company->today()))->totals->payable;
        expect(CreditNotes::issue($company, $invoice, $corrections, $payable)->ok())->toBeTrue();
        $payables[] = $payable;
    }
    $left = CompanyContext::run($company->id, fn () => CreditNoteContent::remaining(DocumentDrafts::load($company, $invoice)))[1]['returnable'];

    expect($payables[0])->toBe(-3)
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::amount(1, $left)], -$left)->data['invoice_outstanding'] ?? null)->toBe(0);
});

/** Dobropis s řečenými částkami `[řádek => haléře]` bez vystavení; `null` je odmítnutí. */
function saidAmountTotals(Company $company, string $invoice, array $said): ?ComputedTotals
{
    return CompanyContext::run($company->id, function () use ($company, $invoice, $said): ?ComputedTotals {
        try {
            return CreditNoteContent::of(DocumentDrafts::load($company, $invoice), array_map(CreditNotes::amount(...), array_keys($said), $said), CreditNotes::REASON, 14, $company->today())->totals;
        } catch (Rejection) {
            return null;
        }
    });
}

it('haléřové zbytky: DPH, kterou by podle pravidla neměl kdo nést, ponese opravená položka', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, saidAmountInvoice([[13, 'standard'], [10, 'standard'], [28, 'standard']]));
    foreach ([[2 => 8], [1 => 9, 2 => 2, 3 => 11], [2 => 4]] as $said) {
        expect(CreditNotes::issue($company, $invoice, array_map(CreditNotes::amount(...), array_keys($said), $said), -array_sum($said))->reason)->toBeNull();
    }

    // Základ −2 má po zaokrouhlení DPH 0 a přenesený haléř je proti jeho znaménku; základ −12 nese dva haléře místo tří.
    expect(array_map(fn (array $said): array => array_intersect_key((array) saidAmountTotals($company, $invoice, $said), ['base' => 0, 'vat' => 0, 'total' => 0]), [[1 => 1], [3 => 13]]))->toBe([
        ['base' => -2, 'vat' => 1, 'total' => -1],
        ['base' => -12, 'vat' => -1, 'total' => -13],
    ]);
});

it('všechno, co za položku zbývá, ji vrátí celou, i když faktura nese haléř DPH navíc', function () {
    $company = Companies::create('Hájek');
    // Základ 50 haléřů má DPH 11, základ 49 jen 10: vrácený haléř jde z ceny a DPH zůstane o haléř vyšší.
    $invoice = CreditNotes::invoice($company, saidAmountInvoice([[20, 'standard'], [30, 'standard']]));
    $remaining = fn (): array => CompanyContext::run($company->id, fn () => CreditNoteContent::remaining(DocumentDrafts::load($company, $invoice)));
    expect(CreditNotes::issue($company, $invoice, [CreditNotes::amount(1, 1)], -1)->reason)->toBeNull();
    $said = $remaining()[2]['returnable'];

    expect(CreditNotes::issue($company, $invoice, [CreditNotes::amount(2, $said)], -$said)->reason)->toBeNull()
        ->and($remaining()[2])->toMatchArray(['amount' => 0, 'returnable' => 0]);
});

it('drobné faktury: každá částka do zbytku položky projde přesně, DPH se od vzorce neliší víc než o haléř a po vrácení všeho nezbudou žádné peníze', function () {
    $company = Companies::create('Hájek');
    mt_srand(2563);
    $wrong = [];
    foreach (range(1, 25) as $case) {
        $prices = array_map(fn (): int => mt_rand(1, 40), range(1, mt_rand(1, 3)));
        $invoice = CreditNotes::invoice($company, saidAmountInvoice(array_map(fn (int $price): array => [$price, 'standard'], $prices)));
        $vat = DocumentDrafts::load($company, $invoice)->totals['vat'];
        $remaining = fn (): array => CompanyContext::run($company->id, fn () => CreditNoteContent::remaining(DocumentDrafts::load($company, $invoice)));
        for ($round = 0; $round < 10 && ($open = array_filter(array_column($remaining(), 'returnable'))) !== []; $round++) {
            $index = array_rand($open);
            foreach (range(1, $open[$index]) as $said) {
                if (saidAmountTotals($company, $invoice, [$index + 1 => $said])?->total !== -$said) {
                    $wrong[] = [$case, $prices, $index + 1, $said];
                }
            }
            $said = $round < 5 ? mt_rand(1, $open[$index]) : $open[$index];
            $result = CreditNotes::issue($company, $invoice, [CreditNotes::amount($index + 1, $said)], -$said);
            $vat += DocumentDrafts::load($company, (string) ($result->data['document_id'] ?? ''))->totals['vat'];
            $left = $remaining();
            $base = array_sum(array_column($left, 'amount'));
            if (abs($vat - (int) round($base * 0.21)) > 1 || ($said === $open[$index] && $left[$index + 1]['amount'] !== 0)) {
                $wrong[] = [$case, $prices, 'DPH zbytku' => $vat, 'základ' => $base, 'položka' => $left[$index + 1]];
            }
        }
        // Položka za haléř s DPH −1 zákazníka nic nestojí, takže ji řečenou částkou vrátit nejde; peněz nezbývá nic.
        if (array_sum(array_column($remaining(), 'amount')) + $vat !== 0) {
            $wrong[] = [$case, $prices, 'zbylo' => $remaining(), 'DPH' => $vat];
        }
    }

    expect($wrong)->toBe([]);
});
