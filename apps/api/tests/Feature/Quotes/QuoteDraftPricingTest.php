<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Company\Company;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;

/*
 * Položky nabídky ze stejného převodu a ocenění jako koncept faktury (#1528): položky, jak je pošle model, převede
 * `SaidInvoiceLines`, ocení `DraftLines::priced()` s cenami firmy a nabídka z nich dostane jen `QuoteLine`
 * s týmž dnem plnění a způsobem platby (`DraftLines::quoteContent()`, #1529). Druhý výpočet ani druhá validace položky nevzniká.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | položka z ceníku | cena a sazba z ceníku, `origin price_list`, ID položky ceníku |
 * | řečená cena u položky ceníku | `origin said` s ID položky ceníku (#1224) |
 * | volná položka u plátce bez řečené sazby | výchozí sazba s `vat_estimated` |
 * | odeslání verze s odhadem | odmítnuto `quote_incomplete`, verze zůstane koncept |
 * | volná položka s cenou za jednotku bez jednotky | odmítnuto, jako u faktury (#1160) |
 * | neplátce | bez sazby, bez odhadu |
 * | plátce i neplátce, tytéž položky | součty nabídky (DPH, k úhradě) jsou součty konceptu faktury |
 */

/** Plátce s potvrzenou položkou ceníku se sníženou sazbou za 350 Kč/m²; vrátí firmu a ID položky. */
function quotePricingPayer(): array
{
    $company = Companies::create('Hájek');
    PriceList::vatPayer($company, true);
    $item = CompanyActions::string(PriceList::add($company, vatCode: 'reduced')->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::acceptSignatures();
    expect(PriceList::confirm($company, $item)->ok())->toBeTrue();

    return [$company, $item];
}

/**
 * Koncept nabídky nové zakázky z položek `$lines`, jak je pošle model: převod a ocenění konceptu faktury, pak `CreateQuote`.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function quotePricingDraft(Company $company, array $lines, string $phone = '777123456'): Result
{
    $job = Jobs::create($company, People::create($company, 'Jan Novák', $phone));
    $content = CompanyContext::run($company->id, fn () => quotePricingPriced($lines)->quoteContent(null));

    return CompanyActions::run($company, new CreateQuote($job, $content));
}

/**
 * Položky `$lines` oceněné jako koncept faktury s cenami firmy z kontextu, dnes, bezhotovostně.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function quotePricingPriced(array $lines): DraftLines
{
    $prices = CompanyPrices::current([]);

    return DraftLines::priced(SaidInvoiceLines::from($lines), $prices, $prices->taxableDate, PaymentMethod::Cashless);
}

/**
 * Uložené položky nabídky jen se sloupci, o které tu jde.
 *
 * @return list<array<string, mixed>>
 */
function quotePricingLines(Company $company, string $quote): array
{
    $columns = ['name', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id', 'vat_estimated'];

    return array_map(fn (array $line) => array_intersect_key($line, array_flip($columns)), Quotes::lines($company, $quote));
}

it('položka z ceníku má cenu a sazbu z ceníku, řečená cena u ní je řečená s odkazem na ceník a volná položka plátce má odhad výchozí sazby', function () {
    [$company, $item] = quotePricingPayer();

    $result = quotePricingDraft($company, [
        ['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null],
        ['name' => 'Pokládka vinylu', 'quantity' => '5', 'unit' => 'square_metre', 'unit_price' => 300, 'price_list_item_id' => $item, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null],
    ]);

    expect($result->ok())->toBeTrue()
        ->and(quotePricingLines($company, $result->data['quote_id']))->toEqual([
            ['name' => 'Pokládka vinylu', 'unit' => 'square_metre', 'unit_price' => 35000, 'vat_code' => 'reduced', 'vat_mode' => 'standard', 'vat_rate_bp' => 1200, 'origin' => 'price_list', 'price_list_item_id' => $item, 'vat_estimated' => false],
            ['name' => 'Pokládka vinylu', 'unit' => 'square_metre', 'unit_price' => 30000, 'vat_code' => 'reduced', 'vat_mode' => 'standard', 'vat_rate_bp' => 1200, 'origin' => 'said', 'price_list_item_id' => $item, 'vat_estimated' => false],
            ['name' => 'Práce', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'vat_code' => 'standard', 'vat_mode' => 'standard', 'vat_rate_bp' => 2100, 'origin' => 'said', 'price_list_item_id' => null, 'vat_estimated' => true],
        ]);
});

it('verzi s odhadnutou sazbou nejde odeslat; s řečenou sazbou odejde', function () {
    [$company] = quotePricingPayer();
    $line = ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null];
    $estimated = quotePricingDraft($company, [[...$line, 'vat_code' => 'reduced'], [...$line, 'vat_code' => null]])->data['quote_id'];
    $said = quotePricingDraft($company, [[...$line, 'vat_code' => 'reduced']], '777123457')->data['quote_id'];

    $rejected = Quotes::run($company, SendQuote::direct($estimated, 1));

    expect($rejected->outcome)->toBe(Outcome::Rejected)
        ->and($rejected->data['code'])->toBe('quote_incomplete')
        ->and($rejected->data['unknown_lines'])->toBe([2])
        ->and(Quotes::revision($company, $estimated)->sent_at)->toBeNull()
        ->and(Quotes::run($company, SendQuote::direct($said, 1))->ok())->toBeTrue();
});

it('neplatná řečená cena u položky z ceníku se odmítne, nepřebije ji tiše cena z ceníku (review #2065 S1)', function (int|float $said) {
    [$company, $item] = quotePricingPayer();

    expect(fn () => quotePricingDraft($company, [['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => null, 'unit_price' => $said, 'price_list_item_id' => $item, 'vat_code' => null]]))
        ->toThrow(fn (Rejection $rejection) => expect([$rejection->reasonCode, $rejection->getMessage()])->toBe(['invalid_document_line', 'Položka 1: '.MoneyInput::INVALID]))
        ->and(CompanyActions::count($company, 'quotes'))->toBe(0);
})->with(['víc než dvě desetinná místa' => [380.555], 'záporná' => [-350]]);

it('řečená cena s haléři u položky z ceníku je řečená cena s odkazem na ceník', function () {
    [$company, $item] = quotePricingPayer();

    $result = quotePricingDraft($company, [['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => null, 'unit_price' => 380.5, 'price_list_item_id' => $item, 'vat_code' => null]]);

    expect(array_map(fn (array $line) => [$line['unit_price'], $line['origin'], $line['price_list_item_id']], quotePricingLines($company, $result->data['quote_id'])))
        ->toBe([[38050, 'said', $item]]);
});

it('volná položka s cenou za jednotku bez jednotky se odmítne jako u faktury a nabídka nevznikne', function () {
    [$company] = quotePricingPayer();

    expect(fn () => quotePricingDraft($company, [['name' => 'Dlažba', 'quantity' => '12', 'unit' => null, 'unit_price' => 1400, 'price_list_item_id' => null, 'vat_code' => 'standard']]))
        ->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe('invalid_unit'))
        ->and(CompanyActions::count($company, 'quotes'))->toBe(0);
});

it('neplátce má položku bez sazby a bez odhadu, i když model sazbu pošle', function () {
    $company = Companies::create('Hájek');

    $result = quotePricingDraft($company, [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => 'standard']]);

    expect($result->ok())->toBeTrue()
        ->and(quotePricingLines($company, $result->data['quote_id']))->toEqual([
            ['name' => 'Práce', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'vat_code' => null, 'vat_mode' => 'non_payer', 'vat_rate_bp' => 0, 'origin' => 'said', 'price_list_item_id' => null, 'vat_estimated' => false],
        ]);
});

it('odhad jde jen u sazby, kterou položka má; databáze drží totéž', function () {
    $company = Companies::create('Hájek');
    $quote = Quotes::create($company);

    expect(fn () => CompanyActions::run($company, new RunStatement('update quote_lines set vat_estimated = true where revision_id = ?', [Quotes::revision($company, $quote)->id])))
        ->toThrow(QueryException::class, 'quote_lines_vat_estimated_check');
});

it('součty nabídky jsou ze stejných položek tytéž jako součty konceptu faktury', function (bool $payer) {
    $company = Companies::create('Hájek');
    PriceList::vatPayer($company, $payer);
    $lines = [
        ['name' => 'Dlažba', 'quantity' => '12.5', 'unit' => 'square_metre', 'unit_price' => 1400, 'price_list_item_id' => null, 'vat_code' => 'reduced'],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 18333.33, 'price_list_item_id' => null, 'vat_code' => 'standard'],
    ];

    $quote = quotePricingDraft($company, $lines)->data['quote_id'];
    $draft = CompanyContext::run($company->id, fn () => quotePricingPriced($lines)->totals->toArray());

    expect(Quotes::revision($company, $quote)->totals)->toEqual($draft)
        ->and($draft['payable'])->toBeGreaterThan(0)
        ->and($draft['vat'] > 0)->toBe($payer);
})->with(['plátce' => [true], 'neplátce' => [false]]);
