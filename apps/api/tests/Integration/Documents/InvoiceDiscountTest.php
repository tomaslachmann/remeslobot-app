<?php

use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Pdf\Poppler;
use Tests\Support\Quotes;

/*
 * Faktura se slevou (#2563): koncept faktury z přijaté nabídky nese slevy stejně jako verze nabídky (co řemeslník
 * řekl; řádky slev dopočítá týž výpočet), vystavená faktura vyjde na haléř jako přijatá nabídka a dobropis celé faktury
 * je její zrcadlo po řádcích i po sazbách. Nabídka: obklad 20 m² × 350 Kč (21 %), montáž 10 h × 100 Kč (12 %); klíče
 * řádků 1 a 2. Čísla jsou z tabulky peněz schválené u nabídky (PR #2484), nic nového se nepočítá.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | plátce, 10 % na obklad a 500 Kč s DPH z celé nabídky (řádek 25) | faktura: Obklad, „Sleva 10 % – Obklad“ −700, Montáž, „Sleva 500 Kč s DPH (21 %)“ −360,29, „Sleva 500 Kč s DPH (12 %)“ −57,19; 6 882,52 + 1 360,48 = 8 243 Kč, součty shodné s přijatou verzí |
 * | dobropis celé té faktury | zrcadlo po řádcích, po sazbách i k úhradě; řádky slev kladné |
 * | dobropis všech položek bez řádků slev | odmítnuto: vrátil by víc, než je na faktuře po slevě |
 * | dobropis jen řádku slevy | odmítnuto: dobropis by fakturu zdražil |
 * | dobropis 5 m² obkladu | projde: žádná sazba nezůstane záporná |
 * | dobropis řádku slevy záporným množstvím nebo víc než celého | odmítnuto |
 * | k faktuře přibude položka (vícepráce) | koruny zůstanou, procenta na položku se nemění; karta ukáže řádky slev jako slevy |
 * | neplátce, 10 % z celé nabídky, přibude materiál 3 000 (řádek 29) | sleva se přepočte na −1 100, k úhradě 9 900 Kč |
 * | obklad 20 → 30 m² (řádek 30) | „Sleva 10 % – Obklad“ −1 050; klíč řádku drží položka na svém místě |
 * | obklad z faktury zmizí | sleva na něj zmizí s ním a výsledek úpravy ji jmenuje |
 * | po úpravě je sleva větší než cena | nezapíše se nic, důvod schválenou větou |
 * | položka s odhadem sazby za řádkem slevy | odhad zůstane u ní v konceptu i na kartě; řádek slevy ho nemá |
 * | hotově (řádek 19) | k úhradě zaokrouhleno jako v nabídce |
 * | PDF faktury a dobropisu (skutečný Typst, text přes poppler), ISDOC | řádky slev se znaménkem, rekapitulace a součty po slevě; ISDOC projde XSD 6.0.2 |
 */

uses(CleanDatabase::class);

/** Obklad a montáž v režimu firmy: plátce 21 % a 12 %, neplátce bez sazby. */
function invoiceDiscountLines(bool $payer): array
{
    return [
        new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 35000, $payer ? 'standard' : 'non_payer', $payer ? 'standard' : null, 'said', key: 1),
        new QuoteLine('Montáž', '10.000', Unit::Hour, 10000, $payer ? 'standard' : 'non_payer', $payer ? 'reduced' : null, 'said', key: 2),
    ];
}

/**
 * Přijatá nabídka se slevami `$discounts` a koncept faktury z ní.
 *
 * @param  list<AppliedDiscount>  $discounts
 * @return array{Company, string, string} firma, nabídka, koncept
 */
function invoiceDiscountDraft(bool $payer, array $discounts, PaymentMethod $method = PaymentMethod::Cashless): array
{
    $company = DiscountedInvoices::company($payer);
    $content = new QuoteContent(invoiceDiscountLines($payer), 'net', (string) $company->today(), null, $method, $discounts);
    $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content);

    return [$company, $quote, DiscountedInvoices::draft($company, $quote)];
}

/** Úprava konceptu úplným seznamem položek, jak ji posílá nástroj i karta: bez klíčů řádků a bez slev. */
function invoiceDiscountRevise(Company $company, string $draft, Closure $edit): Result
{
    $stored = CompanyContext::run($company->id, fn () => DraftLines::of(Document::query()->findOrFail($draft)));
    $sent = array_map(fn (DraftLine $line): DraftLine => $line->withKey(null), $edit($stored));

    return CompanyActions::run($company, new ReviseInvoiceDraft($draft, DocumentDrafts::load($company, $draft)->version, array_values($sent)));
}

function invoiceDiscountBoth(): array
{
    return [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)];
}

afterEach(fn () => Turns::repairInserts());

it('plátce, sleva na položku a koruny z celé nabídky: faktura nese řádky slev a vyjde na haléř jako přijatá verze', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());

    $invoice = DiscountedInvoices::issue($company, $draft);

    $accepted = Quotes::revision($company, $quote);
    expect(DiscountedInvoices::rows($company, $draft))->toBe([
        ['Obklad', '20.000', 35000, 'said', 1],
        ['Sleva 10 % – Obklad', '1.000', -70000, 'discount', null],
        ['Montáž', '10.000', 10000, 'said', 2],
        ['Sleva 500 Kč s DPH (21 %)', '1.000', -36029, 'discount', null],
        ['Sleva 500 Kč s DPH (12 %)', '1.000', -5719, 'discount', null],
    ])
        ->and($invoice->state)->toBe(Document::ISSUED)
        ->and([$invoice->totals['base'], $invoice->totals['vat'], $invoice->totals['payable']])->toBe([688252, 136048, 824300])
        ->and($invoice->totals)->toBe($accepted->totals)
        ->and($invoice->discounts)->toBe($accepted->discounts);
});

it('dobropis celé faktury se slevou je její zrcadlo po řádcích, po sazbách i k úhradě', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());
    $invoice = DiscountedInvoices::issue($company, $draft);

    $credit = PdfDocuments::creditNote($company, $invoice);

    $mirror = fn (array $rows): array => array_map(fn (array $row): array => array_map(fn (int $amount): int => -$amount, array_intersect_key($row, array_flip(['amount', 'base', 'vat', 'total']))), $rows);
    $amounts = fn (array $rows): array => array_map(fn (array $row): array => array_intersect_key($row, array_flip(['amount', 'base', 'vat', 'total'])), $rows);
    expect(array_map(fn (array $row): array => array_slice($row, 0, 4), DiscountedInvoices::rows($company, $credit->id)))->toBe([
        ['Obklad', '-20.000', 35000, 'said'],
        ['Sleva 10 % – Obklad', '-1.000', -70000, 'discount'],
        ['Montáž', '-10.000', 10000, 'said'],
        ['Sleva 500 Kč s DPH (21 %)', '-1.000', -36029, 'discount'],
        ['Sleva 500 Kč s DPH (12 %)', '-1.000', -5719, 'discount'],
    ])
        ->and($amounts($credit->totals['lines']))->toBe($mirror($invoice->totals['lines']))
        ->and($amounts($credit->totals['recap']))->toBe($mirror($invoice->totals['recap']))
        ->and([$credit->totals['base'], $credit->totals['vat'], $credit->totals['total'], $credit->totals['payable']])->toBe([-688252, -136048, -824300, -824300])
        // Po dobropisu z faktury nezbývá nic, ani z řádků slev.
        ->and(array_column(CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice)), 'amount'))->toBe([0, 0, 0, 0, 0]);
});

it('dobropis faktury se slevou nevrátí víc, než je na faktuře po slevě, a fakturu nezdraží', function (array $corrections, string $code, string $reason) {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());
    $invoice = DiscountedInvoices::issue($company, $draft);

    $result = CreditNotes::issue($company, $invoice->id, $corrections, -1);

    expect([$result->ok(), $result->rejectionCode(''), $result->reason])->toBe([false, $code, $reason])
        ->and(DocumentDrafts::count($company))->toBe(2);
})->with([
    'všechny položky bez řádků slev' => [[CreditNotes::quantity(1, '20'), CreditNotes::quantity(3, '10')], 'credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.'],
    'celá sazba 12 % bez své slevy' => [[CreditNotes::quantity(3, '10')], 'credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.'],
    'jen řádek slevy' => [[CreditNotes::quantity(2, '1')], 'invalid_correction', 'Dobropis musí částku faktury snížit.'],
    'řádek slevy částkou, která slevu zvětšuje' => [[CreditNotes::quantity(1, '20'), CreditNotes::amount(2, 10000)], 'invalid_correction', 'Oprava musí částku položky snížit.'],
    'řádek slevy dvakrát celý' => [[CreditNotes::quantity(1, '20'), CreditNotes::quantity(2, '2')], 'credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími opravil víc, než je na položce faktury.'],
]);

it('část faktury se slevou vrátit jde, dokud žádná sazba nezůstane záporná', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());
    $invoice = DiscountedInvoices::issue($company, $draft);

    // 5 m² obkladu po 350 Kč: základ 1 750 Kč, DPH 21 % 367,50 Kč.
    $credit = PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(1, '5')], -211750);

    expect([$credit->totals['base'], $credit->totals['vat'], $credit->totals['payable']])->toBe([-175000, -36750, -211750]);
});

it('k faktuře se slevou přibude položka: koruny zůstanou, sleva na položku se nemění a karta ukáže řádky slev', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());

    $result = invoiceDiscountRevise($company, $draft, fn (array $lines) => [...$lines, new DraftLine('Lišty', '1', Unit::LumpSum, 50000, 'standard', 'said')]);

    $card = CompanyContext::run($company->id, fn () => InvoiceCardInput::of(Document::query()->findOrFail($draft), PaymentMethod::Cashless, 14));
    expect($result->ok())->toBeTrue()
        ->and($result->data['dropped_discounts'])->toBe([])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2], $row[4]], DiscountedInvoices::rows($company, $draft)))->toBe([
            ['Obklad', 35000, 1],
            ['Sleva 10 % – Obklad', -70000, null],
            ['Montáž', 10000, 2],
            ['Lišty', 50000, null],
            // 500 Kč s DPH se dělí v poměru cen s DPH po slevě na položku: 8 228 Kč ve 21 % a 1 120 Kč ve 12 %,
            // tedy 440,09 Kč a 59,91 Kč s DPH; řádky jsou bez DPH.
            ['Sleva 500 Kč s DPH (21 %)', -36371, null],
            ['Sleva 500 Kč s DPH (12 %)', -5349, null],
        ])
        // Bez slevy z celé nabídky 6 800 × 1,21 + 1 000 × 1,12 = 9 348 Kč; po ní o 500 Kč míň.
        ->and($card['payable'])->toBe(884800)
        ->and(array_map(fn (array $line): array => [$line['name'], $line['total'], $line['discount'] ?? false], $card['preview']['lines']))->toBe([
            ['Obklad', 847000, false],
            ['Sleva 10 % – Obklad', -84700, true],
            ['Montáž', 112000, false],
            ['Lišty', 60500, false],
            ['Sleva 500 Kč s DPH (21 %)', -44009, true],
            ['Sleva 500 Kč s DPH (12 %)', -5991, true],
        ]);
});

it('neplátce, procenta z celé nabídky: po přidání materiálu se sleva přepočte, po zdražení položky taky', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote)]);
    $payable = fn (): int => CompanyContext::run($company->id, fn () => InvoiceCardInput::of(Document::query()->findOrFail($draft), PaymentMethod::Cashless, 14)['payable']);
    $before = $payable();

    invoiceDiscountRevise($company, $draft, fn (array $lines) => [...$lines, new DraftLine('Materiál', '1', Unit::LumpSum, 300000, null, 'said')]);

    expect($before)->toBe(720000)
        ->and(array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $draft)))->toBe([['Obklad', 35000], ['Montáž', 10000], ['Materiál', 300000], ['Sleva 10 %', -110000]])
        ->and($payable())->toBe(990000);
});

it('sleva na položku drží položku klíčem řádku: změna množství ji přepočte, zmizelá položka ji vezme s sebou', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    $more = invoiceDiscountRevise($company, $draft, fn (array $lines) => [new DraftLine('Obklad', '30', Unit::SquareMetre, 35000, null, 'said'), $lines[1]]);
    $rows = DiscountedInvoices::rows($company, $draft);
    $gone = invoiceDiscountRevise($company, $draft, fn (array $lines) => [$lines[1]]);

    expect([$more->ok(), $more->data['dropped_discounts']])->toBe([true, []])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2], $row[4]], $rows))->toBe([['Obklad', 35000, 1], ['Sleva 10 % – Obklad', -105000, null], ['Montáž', 10000, 2]])
        // Výsledek akce nese zmizelou slevu jako data bez názvu položky; slovy ji řekne nástroj (`ProposeInvoiceFromQuoteTest`).
        ->and([$gone->ok(), $gone->data['dropped_discounts']])->toEqual([true, [(new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)))->data()]])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2], $row[4]], DiscountedInvoices::rows($company, $draft)))->toBe([['Montáž', 10000, 2]])
        ->and(DocumentDrafts::load($company, $draft)->discounts)->toBe([]);
});

it('úprava, po které je sleva větší než cena, se nezapíše a řekne proč', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $before = DiscountedInvoices::rows($company, $draft);

    $result = invoiceDiscountRevise($company, $draft, fn (array $lines) => [new DraftLine('Obklad', '1', Unit::SquareMetre, 30000, null, 'said')]);

    expect([$result->ok(), $result->rejectionCode(''), $result->reason])->toBe([false, 'discount_over_price', 'Sleva 500 Kč je větší než cena 300 Kč, ze které se odečítá.'])
        ->and(DiscountedInvoices::rows($company, $draft))->toBe($before);
});

it('odhad sazby zůstane u své položky i za řádkem slevy; řádek slevy odhad nemá', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    $result = invoiceDiscountRevise($company, $draft, fn (array $lines) => [$lines[0], new DraftLine('Montáž', '10', Unit::Hour, 10000, 'reduced', 'said', vatEstimated: true)]);

    $card = CompanyContext::run($company->id, fn () => InvoiceCardInput::of(Document::query()->findOrFail($draft), PaymentMethod::Cashless, 14));
    $stored = CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $draft)->orderBy('position')->pluck('vat_estimated', 'name')->all());
    expect($result->ok())->toBeTrue()
        ->and($stored)->toBe(['Obklad' => false, 'Sleva 10 % – Obklad' => false, 'Montáž' => true])
        ->and(array_column($card['preview']['lines'], 'vat_estimated', 'name'))->toBe(['Obklad' => false, 'Sleva 10 % – Obklad' => false, 'Montáž' => true]);
});

it('hotově: faktura se slevou je k úhradě zaokrouhlená stejně jako přijatá nabídka', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(true, [new AppliedDiscount(new AmountDiscount(12345), new WholeQuote)], PaymentMethod::Cash);

    $invoice = DiscountedInvoices::issue($company, $draft, PaymentMethod::Cash);
    $credit = PdfDocuments::creditNote($company, $invoice);

    expect($invoice->totals)->toBe(Quotes::revision($company, $quote)->totals)
        ->and($invoice->totals['payable'] % 100)->toBe(0)
        ->and([$credit->totals['total'], $credit->totals['cash_rounding'], $credit->totals['payable']])->toBe([-$invoice->totals['total'], -$invoice->totals['cash_rounding'], -$invoice->totals['payable']]);
});

it('PDF faktury se slevou a dobropisu k ní tiskne řádky slev se znaménkem a součty po slevě; ISDOC projde XSD', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());
    $invoice = DiscountedInvoices::issue($company, $draft);
    $credit = PdfDocuments::creditNote($company, $invoice);

    $text = Poppler::flat(Poppler::text(PdfDocuments::pdf($company, $invoice)));
    $mirror = Poppler::flat(Poppler::text(PdfDocuments::pdf($company, $credit)));
    $valid = function (Document $document) use ($company): bool {
        $dom = new DOMDocument;
        $dom->loadXML(CompanyContext::run($company->id, fn () => IsdocWriter::write($document)));

        return $dom->schemaValidate(base_path('tests/Fixtures/Isdoc/schema/isdoc-invoice-6.0.2.xsd'));
    };

    expect($text)->toContain(
        'Sleva 10 % – Obklad 1 paušál',
        '−700 21 % −700',
        'Sleva 500 Kč s DPH (21 %) 1 paušál −360,29 21 % −360,29',
        'Sleva 500 Kč s DPH (12 %) 1 paušál −57,19 12 % −57,19',
        '21 % 5 939,71 1 247,34 7 187,05',
        '12 % 942,81 113,14 1 055,95',
        '6 882,52 Kč 1 360,48 Kč Celkem k úhradě 8 243 Kč',
    )
        ->and($mirror)->toContain(
            '−700 21 % 700',
            'Sleva 500 Kč s DPH (21 %) −1 paušál −360,29 21 % 360,29',
            'Sleva 500 Kč s DPH (12 %) −1 paušál −57,19 12 % 57,19',
            '21 % −5 939,71 −1 247,34 −7 187,05',
            '12 % −942,81 −113,14 −1 055,95',
            '−6 882,52 Kč −1 360,48 Kč Částka dobropisu −8 243 Kč',
        )
        ->and([$valid($invoice), $valid($credit)])->toBe([true, true]);
});
