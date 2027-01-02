<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Json\CanonicalJson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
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
 * | dobropis řečenou částkou | vrátí se přesně ona, sleva se na ni podruhé neuplatní |
 * | dobropis částkou větší, než je po slevě | odmítnuto: vrátil by víc, než je na faktuře po slevě |
 * | dobropis řádku slevy, nebo položky se slevou 100 % | odmítnuto: fakturu nesníží |
 * | částečný dobropis | s položkou se poměrně vrátí i sleva; dobropis zbytku dorovná fakturu na haléř |
 * | faktura po částech z téže nabídky | koruny (z celé nabídky i na položku) jen na první vystavené; druhou s nimi vystavit nejde |
 * | dobropis k první faktuře, pak další faktura z téže nabídky | dostane díl slevy, který se vrátil: storno obkladu z 8 000 − 500 → „Sleva 437,50 Kč“, dohromady 7 500 Kč |
 * | plátce, 10 000 Kč bez DPH z obkladu 70 000 (21 %) a montáže 10 000 (12 %), fakturuje se po částech | montáž nese 1 250, obklad 8 750, v kterémkoli pořadí; dohromady přijatých 83 912,50 Kč |
 * | koncept založený před stornem první faktury | slevu po stornu zase nese; karta z doby před ním se nevystaví |
 * | položka se slevou rozdělená na dva řádky | sleva platí na oba |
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

it('dobropis faktury se slevou, který nejde: vrátil by víc, než je po slevě, nebo by fakturu nesnížil', function (array $corrections, string $code, string $reason) {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());
    $invoice = DiscountedInvoices::issue($company, $draft);

    $result = CreditNotes::issue($company, $invoice->id, $corrections, -1);

    expect([$result->ok(), $result->rejectionCode(''), $result->reason])->toBe([false, $code, $reason])
        ->and(DocumentDrafts::count($company))->toBe(2);
})->with([
    // Obklad stojí 7 000 Kč, po slevách zbývá ve 21 % 5 939,71 Kč a s DPH 7 187,05 Kč; montáž 1 000 Kč, ve 12 % zbývá
    // 942,81 Kč a s DPH 1 055,95 Kč.
    'částka větší než obklad po slevě' => [[CreditNotes::amount(1, 718706)], 'credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.'],
    'částka větší než montáž po slevě, i když se zároveň vrací celý obklad' => [[CreditNotes::quantity(1, '20'), CreditNotes::amount(3, 105596)], 'credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.'],
    'částka bez DPH větší než obklad po slevě' => [[CreditNotes::amountWithoutVat(1, 593972)], 'credit_exceeds_invoice', 'Dobropis by vrátil víc, než kolik je na faktuře po slevě.'],
    'nulová částka' => [[CreditNotes::amount(1, 0)], 'invalid_correction', 'Oprava musí částku položky snížit.'],
    'jen řádek slevy' => [[CreditNotes::quantity(2, '1')], 'invalid_correction', 'Dobropis musí částku faktury snížit.'],
    'řádek slevy vedle položky' => [[CreditNotes::quantity(1, '20'), CreditNotes::quantity(2, '1')], 'invalid_correction', 'Dobropis musí částku faktury snížit.'],
    'víc než celá položka' => [[CreditNotes::quantity(1, '21')], 'credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími opravil víc, než je na položce faktury.'],
]);

it('dobropis položky se slevou 100 % nic nevrací, a proto nevznikne; celou fakturu i s ní vrátit jde', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, [new AppliedDiscount(new PercentDiscount(10000), new QuoteItem(1))]);
    $invoice = DiscountedInvoices::issue($company, $draft);

    $free = CreditNotes::issue($company, $invoice->id, [CreditNotes::quantity(1, '5')], 0);
    $nothing = CreditNotes::issue($company, $invoice->id, [CreditNotes::amount(1, 0), CreditNotes::quantity(3, '1')], -11200);
    $whole = PdfDocuments::creditNote($company, $invoice);

    expect([$free->ok(), $free->reason])->toBe([false, 'Dobropis musí částku faktury snížit.'])
        // Nulová částka u položky, která po slevě nic nestojí, ji potichu nevrátí celou.
        ->and([$nothing->ok(), $nothing->reason])->toBe([false, 'Oprava musí částku položky snížit.'])
        ->and($whole->totals['payable'])->toBe(-112000);
});

it('fakturu, která je po slevě celá za nulu, stornovat jde', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new PercentDiscount(10000), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, $draft);

    $credit = PdfDocuments::creditNote($company, $invoice);

    expect([$invoice->totals['payable'], $credit->totals['payable']])->toBe([0, 0])
        ->and(array_column(CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice)), 'amount'))->toBe([0, 0, 0]);
});

it('„vrať půlku obkladu“: s položkou se poměrně vrátí i sleva a zbytek dorovná fakturu na haléř', function () {
    // Příklad zakladatele (28. 12. 2026): obklad 8 000 Kč, pokládka 2 000 Kč, sleva 10 %; zaplaceno po slevě 3 600 Kč.
    $company = DiscountedInvoices::company(false);
    $content = new QuoteContent([
        new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 40000, 'non_payer', null, 'said', key: 1),
        new QuoteLine('Pokládka', '1.000', Unit::LumpSum, 200000, 'non_payer', null, 'said', key: 2),
    ], 'net', (string) $company->today(), null, discounts: [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content)));

    $half = PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(1, '10')], -360000);
    $rest = PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(1, '10'), CreditNotes::quantity(2, '1')], -540000);

    expect(array_map(fn (array $row): array => array_slice($row, 0, 4), DiscountedInvoices::rows($company, $half->id)))->toBe([
        ['Obklad', '-10.000', 40000, 'said'],
        ['Sleva 10 %', '-1.000', -40000, 'discount'],
    ])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $rest->id)))->toBe([['Obklad', 40000], ['Pokládka', 200000], ['Sleva 10 %', -60000]])
        ->and($invoice->totals['payable'])->toBe(900000);
});

it('sleva na poslední položku se vrací jen s ní, sleva z celé nabídky s každou položkou ze stejné sazby', function () {
    // Neplátce: obklad 7 000, montáž 1 000 s 20 % na montáž (−200), z celku 780 Kč ze 7 800 Kč.
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(78000), new WholeQuote), new AppliedDiscount(new PercentDiscount(2000), new QuoteItem(2))]);
    $invoice = DiscountedInvoices::issue($company, $draft);

    $tiles = PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(1, '10')], -315000);
    $work = PdfDocuments::creditNote($company, $invoice, [CreditNotes::amount(2, 36000)], -36000);

    $rows = fn (string $id): array => array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $id));
    expect($rows($tiles->id))->toBe([['Obklad', 35000], ['Sleva 780 Kč', -35000]])
        ->and($rows($work->id))->toBe([['Montáž', 50000], ['Sleva 20 % – Montáž', -10000], ['Sleva 780 Kč', -4000]]);
});

it('faktura po částech: sleva v korunách je celá na první vystavené faktuře, procenta a sleva na položku na té, kam patří', function () {
    // Neplátce: obklad 7 000 s 10 % na obklad, montáž 1 000, z celku 10 % a 500 Kč.
    $discounts = [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), new AppliedDiscount(new PercentDiscount(1000), new WholeQuote), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)];
    [$company, $quote, $draft] = invoiceDiscountDraft(false, $discounts);
    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[0]]);
    // Koncept slevu nerezervuje: druhá rozpracovaná faktura ji nese taky, dokud se jedna z nich nevystaví.
    $second = DiscountedInvoices::draft($company, $quote);
    $waiting = array_column(DiscountedInvoices::rows($company, $second), 0);

    $card = Issuing::action($company, $second);
    $first = DiscountedInvoices::issue($company, $draft);
    $refused = Issuing::run($company, $card);
    $revised = DiscountedInvoices::revise($company, $second, fn (array $lines) => [$lines[1]]);
    $issued = DiscountedInvoices::issue($company, $second);

    expect($waiting)->toBe(['Obklad', 'Sleva 10 % – Obklad', 'Montáž', 'Sleva 10 %', 'Sleva 500 Kč'])
        // 7 000 − 700 − 630 − 500.
        ->and($first->totals['payable'])->toBe(517000)
        ->and([$refused->ok(), $refused->rejectionCode(''), $refused->reason])->toBe([false, 'discount_already_given', 'Sleva 500 Kč už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám.'])
        ->and($revised->ok())->toBeTrue()
        ->and(array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $second)))->toBe([['Montáž', 10000], ['Sleva 10 %', -10000]])
        ->and($issued->totals['payable'])->toBe(90000);
});

it('plátce: s vrácenou položkou jde jen sleva její sazby', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, $draft);

    // Montáž 1 000 Kč ve 12 %, po slevě 900 Kč a DPH 108 Kč.
    $credit = PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(2, '10')], -100800);

    expect(array_column(DiscountedInvoices::rows($company, $credit->id), 2))->toBe([10000, -10000])
        ->and(array_column($credit->totals['recap'], 'vat_rate_bp'))->toBe([1200]);
});

it('sleva v korunách na položku, která se fakturuje na dvakrát, je celá na první faktuře', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))]);
    $half = fn (array $lines): array => [new DraftLine('Obklad', '10.000', Unit::SquareMetre, 35000, null, 'said')];
    DiscountedInvoices::revise($company, $draft, $half);
    $next = DiscountedInvoices::draft($company, $quote);
    $card = Issuing::action($company, $next);
    $first = DiscountedInvoices::issue($company, $draft);
    $refused = Issuing::run($company, $card);
    DiscountedInvoices::revise($company, $next, $half);

    expect($refused->reason)->toBe('Sleva 300 Kč na položku „Obklad“ už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám.')
        ->and([$first->totals['payable'], DiscountedInvoices::issue($company, $next)->totals['payable']])->toBe([320000, 350000]);
});

it('sleva na položku, která na první faktuře není, čeká na fakturu s ní', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))]);
    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[1]]);
    DiscountedInvoices::issue($company, $draft);

    expect(array_column(DiscountedInvoices::rows($company, DiscountedInvoices::draft($company, $quote)), 0))->toBe(['Obklad', 'Sleva 300 Kč – Obklad', 'Montáž']);
});

it('„vrať mu z obkladu 500 Kč“: vrátí se přesně řečená částka, „všechno za obklad“ pak zbytek po slevě a dohromady je to faktura', function () {
    // Neplátce: obklad 7 000, montáž 1 000, sleva 10 %; k úhradě 7 200 Kč, z toho obklad 6 300 Kč.
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, $draft);
    $returnable = fn (): array => array_column(CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice)), 'returnable');
    $before = $returnable();

    $said = PdfDocuments::creditNote($company, $invoice, [CreditNotes::amount(1, 50000)], -50000);
    $after = $returnable();
    $over = CreditNotes::issue($company, $invoice->id, [CreditNotes::amount(1, 580001)], -580001);
    PdfDocuments::creditNote($company, $invoice, [CreditNotes::amount(1, 580000)], -580000);
    PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(2, '10')], -90000);

    expect(array_map(fn (array $row): array => array_slice($row, 0, 3), DiscountedInvoices::rows($company, $said->id)))->toBe([['Obklad', '-1.000', 55556], ['Sleva 10 %', '-1.000', -5556]])
        ->and([$before, $after])->toBe([[630000, 90000, 0], [580000, 90000, 0]])
        ->and($over->reason)->toBe('Dobropis by vrátil víc, než kolik je na faktuře po slevě.')
        ->and(array_column(CompanyContext::run($company->id, fn () => CreditNoteContent::remaining($invoice)), 'amount'))->toBe([0, 0, 0]);
});

it('víc řečených částek v jednom dobropisu a částka s množstvím: vrátí se jejich přesný součet', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new PercentDiscount(1500), new QuoteItem(1)), new AppliedDiscount(new PercentDiscount(3333), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, $draft);

    $said = PdfDocuments::creditNote($company, $invoice, [CreditNotes::amount(1, 12345), CreditNotes::amount(3, 6789)], -19134);
    // 2 h montáže po 100 Kč mínus 33,33 %.
    $mixed = PdfDocuments::creditNote($company, $invoice, [CreditNotes::amount(1, 50000), CreditNotes::quantity(3, '2')], -63334);

    expect([$said->totals['payable'], $mixed->totals['payable']])->toBe([-19134, -63334]);
});

it('plátce se slevou: řečená částka je s DPH u obou základů cen, bez DPH jen výslovně', function (string $basis, array $correction, array $totals) {
    $company = DiscountedInvoices::company(true, $basis);
    $content = new QuoteContent(invoiceDiscountLines(true), $basis, (string) $company->today(), null, discounts: [new AppliedDiscount(new PercentDiscount(1000), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content)));

    $credit = PdfDocuments::creditNote($company, $invoice, [$correction], $totals[2]);

    expect([$credit->totals['base'], $credit->totals['vat'], $credit->totals['payable']])->toBe($totals);
})->with([
    'ceny bez DPH, „500 Kč“' => ['net', CreditNotes::amount(1, 50000), [-41322, -8678, -50000]],
    'ceny s DPH, „500 Kč“' => ['gross', CreditNotes::amount(1, 50000), [-41322, -8678, -50000]],
    'ceny bez DPH, „500 bez DPH“' => ['net', CreditNotes::amountWithoutVat(1, 50000), [-50000, -10500, -60500]],
    'ceny s DPH, „500 bez DPH“' => ['gross', CreditNotes::amountWithoutVat(1, 50000), [-50000, -10500, -60500]],
]);

it('díl slevy, který se s dobropisem vrátil, dostane další faktura z téže nabídky', function (array $discounts, array $corrections, int $returned, array $rows, int $payable) {
    [$company, $quote, $draft] = invoiceDiscountDraft(false, $discounts);
    $first = DiscountedInvoices::issue($company, $draft);
    $standing = DiscountedInvoices::rows($company, DiscountedInvoices::draft($company, $quote));

    PdfDocuments::creditNote($company, $first, $corrections, -$returned);
    $again = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $again, fn (array $lines) => [$lines[0]])->ok() || throw new UnexpectedValueException('Koncept se nezapsal.');
    $second = DiscountedInvoices::issue($company, $again);

    // Dokud dobropis není, další faktura slevu nenese.
    expect(array_column($standing, 0))->toBe(['Obklad', 'Montáž'])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $again)))->toBe($rows)
        ->and($first->totals['payable'] - $returned + $second->totals['payable'])->toBe($payable);
})->with([
    'sleva z celé nabídky, storno obkladu' => [[new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)], [CreditNotes::quantity(1, '20')], 656250, [['Obklad', 35000], ['Sleva 437,50 Kč', -43750]], 750000],
    'sleva na položku, storno té položky' => [[new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))], [CreditNotes::quantity(1, '20')], 670000, [['Obklad', 35000], ['Sleva 300 Kč – Obklad', -30000]], 770000],
    'sleva na položku, storno jiné položky' => [[new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))], [CreditNotes::quantity(3, '10')], 100000, [['Obklad', 35000]], 1370000],
    'storno celé faktury' => [[new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)], [CreditNotes::quantity(1, '20'), CreditNotes::quantity(2, '10')], 750000, [['Obklad', 35000], ['Sleva 500 Kč', -50000]], 650000],
]);

it('faktura za nulu: další dostane jen to ze slevy, co se s dobropisem vrátilo', function (string $returned, array $discount) {
    $company = DiscountedInvoices::company(false);
    $line = new QuoteLine('Montáž', '5.000', Unit::Hour, 10000, 'non_payer', null, 'said', key: 1);
    $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), new QuoteContent([$line], 'net', (string) $company->today(), null, discounts: [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]));
    $free = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $quote));
    $credit = PdfDocuments::creditNote($company, $free, [CreditNotes::quantity(1, $returned)], 0);
    $next = DiscountedInvoices::draft($company, $quote);

    expect([$free->totals['payable'], $credit->totals['payable']])->toBe([0, 0])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $next)))->toBe([['Montáž', 10000], $discount]);
})->with([
    'dobropis poloviny' => ['2.5', ['Sleva 250 Kč', -25000]],
    'dobropis celé faktury' => ['5', ['Sleva 500 Kč', -50000]],
]);

it('vrácená polovina položky: na další faktuře je k dispozici polovina slevy', function () {
    // Obklad 7 000 − 300; vrátí se půlka obkladu, tedy 3 350 Kč.
    [$company, $quote, $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))]);
    $first = DiscountedInvoices::issue($company, $draft);
    PdfDocuments::creditNote($company, $first, [CreditNotes::quantity(1, '10')], -335000);
    $rest = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $rest, fn (array $lines) => [new DraftLine('Obklad', '10', Unit::SquareMetre, 35000, null, 'said')]);

    expect(array_column(DiscountedInvoices::rows($company, $rest), 2))->toBe([35000, -15000])
        ->and($first->totals['payable'] - 335000 + DiscountedInvoices::issue($company, $rest)->totals['payable'])->toBe(770000);
});

/** Přijatá nabídka plátce: obklad 70 000 Kč (21 %), montáž 10 000 Kč (12 %), sleva 10 000 Kč bez DPH; k úhradě 83 912,50 Kč. */
function invoiceDiscountBeforeVat(array $before = []): array
{
    $company = DiscountedInvoices::company(true);
    $lines = [
        new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 350000, 'standard', 'standard', 'said', key: 1),
        new QuoteLine('Montáž', '10.000', Unit::Hour, 100000, 'standard', 'reduced', 'said', key: 2),
    ];
    $discounts = [...$before, new AppliedDiscount(new AmountDiscount(1000000, beforeVat: true), new WholeQuote)];

    return [$company, DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), new QuoteContent($lines, 'net', (string) $company->today(), null, discounts: $discounts))];
}

it('sleva bez DPH ve dvou sazbách: každá sazba nese svůj díl z nabídky a zákazník zaplatí přijatou cenu', function (array $parts, array $rows, array $before = []) {
    [$company, $quote] = invoiceDiscountBeforeVat($before);
    $said = [];
    $paid = 0;
    foreach ($parts as $part) {
        $draft = DiscountedInvoices::draft($company, $quote);
        DiscountedInvoices::revise($company, $draft, fn (array $lines) => array_map(fn (array $of): DraftLine => new DraftLine($lines[$of[0]]->name, $of[1], $lines[$of[0]]->unit, $lines[$of[0]]->unitPrice, $lines[$of[0]]->vatCode, 'said'), $part));
        $paid += DiscountedInvoices::issue($company, $draft)->totals['payable'];
        $said[] = array_map(fn (array $row): array => [$row[0], $row[2]], array_values(array_filter(DiscountedInvoices::rows($company, $draft), fn (array $row): bool => $row[3] === QuoteLine::DISCOUNT)));
    }

    expect($said)->toBe($rows)->and($paid)->toBe(8391250)->and(Quotes::revision($company, $quote)->totals['payable'])->toBe(8391250);
})->with([
    'nejdřív montáž' => [[[[1, '10']], [[0, '20']]], [[['Sleva 1 250 Kč bez DPH', -125000]], [['Sleva 8 750 Kč bez DPH', -875000]]]],
    'nejdřív obklad' => [[[[0, '20']], [[1, '10']]], [[['Sleva 8 750 Kč bez DPH', -875000]], [['Sleva 1 250 Kč bez DPH', -125000]]]],
    'obklad na dvakrát: díl sazby celý na první' => [[[[0, '10']], [[0, '10'], [1, '10']]], [[['Sleva 8 750 Kč bez DPH', -875000]], [['Sleva 1 250 Kč bez DPH', -125000]]]],
    'vše najednou' => [[[[0, '20'], [1, '10']]], [[['Sleva 10 000 Kč bez DPH (21 %)', -875000], ['Sleva 10 000 Kč bez DPH (12 %)', -125000]]]],
    'před ní sleva na položku, která v nabídce není' => [[[[1, '10']], [[0, '20']]], [[['Sleva 1 250 Kč bez DPH', -125000]], [['Sleva 8 750 Kč bez DPH', -875000]]], [new AppliedDiscount(new AmountDiscount(500), new QuoteItem(9))]],
]);

it('oprava sazby položky slevu bez DPH nesebere: odečte se v nové sazbě', function (array $quoted, array $edit, array $rows, int $payable) {
    $company = DiscountedInvoices::company(true);
    $lines = array_map(fn (array $of): QuoteLine => new QuoteLine($of[0], '10.000', Unit::Hour, $of[1], 'standard', $of[2], 'said', key: $of[3]), $quoted);
    $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), new QuoteContent($lines, 'net', (string) $company->today(), null, discounts: [new AppliedDiscount(new AmountDiscount(1000000, beforeVat: true), new WholeQuote)]));
    $draft = DiscountedInvoices::draft($company, $quote);
    $written = DiscountedInvoices::revise($company, $draft, fn (array $stored) => array_map(fn (array $of): DraftLine => new DraftLine($stored[$of[0]]->name, $of[2] ?? '10', Unit::Hour, $stored[$of[0]]->unitPrice, $of[1], 'said'), $edit));
    $discounts = array_values(array_filter(DiscountedInvoices::rows($company, $draft), fn (array $row): bool => $row[3] === QuoteLine::DISCOUNT));
    $change = CompanyContext::run($company->id, fn () => DiscountsLeft::change(DocumentDrafts::load($company, $draft)));
    $invoice = DiscountedInvoices::issue($company, $draft);
    $next = DiscountedInvoices::draft($company, $quote);

    expect(array_map(fn (array $row): array => [$row[0], $row[2]], $discounts))->toBe($rows)
        ->and(in_array(QuoteLine::DISCOUNT, array_column(DiscountedInvoices::rows($company, $next), 3), true))->toBeFalse()
        ->and($written->data['dropped_discounts'])->toBe([])
        ->and($change)->toBe(['changed' => false, 'taken' => []])
        ->and($invoice->totals['payable'])->toBe($payable);

    // Po stornu celé faktury dostane nová faktura celou slevu znovu, a to jen jednou.
    PdfDocuments::creditNote($company, $invoice);
    $again = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $quote));
    $third = DiscountedInvoices::draft($company, $quote);

    expect($again->totals['payable'])->toBe(Quotes::revision($company, $quote)->totals['payable'])
        ->and(array_filter(DiscountedInvoices::rows($company, $third), fn (array $row): bool => $row[3] === QuoteLine::DISCOUNT))->toBe([]);
})->with([
    'jen obklad, 21 → 12 %' => [[['Obklad', 700000, 'standard', 1]], [[0, 'reduced']], [['Sleva 10 000 Kč bez DPH', -1000000]], 6720000],
    'obklad a montáž, obklad 21 → 12 %' => [[['Obklad', 700000, 'standard', 1], ['Montáž', 100000, 'reduced', 2]], [[0, 'reduced'], [1, 'reduced']], [['Sleva 8 750 Kč bez DPH', -875000], ['Sleva 1 250 Kč bez DPH', -125000]], 7840000],
    'sazby prohozené' => [[['Obklad', 700000, 'standard', 1], ['Montáž', 100000, 'reduced', 2]], [[0, 'reduced'], [1, 'standard']], [['Sleva 10 000 Kč bez DPH (12 %)', -875000], ['Sleva 10 000 Kč bez DPH (21 %)', -125000]], 7918750],
    'dvě položky z 21 %, jedna na 12 %: díl se rozdělí podle cen' => [[['Obklad', 700000, 'standard', 1], ['Lišty', 100000, 'standard', 2]], [[0, 'standard'], [1, 'reduced']], [['Sleva 10 000 Kč bez DPH (21 %)', -875000], ['Sleva 10 000 Kč bez DPH (12 %)', -125000]], 8391250],
]);

it('oprava sazby, pak storno jedné položky: vrátí se jen její díl a nová faktura ho dostane zpátky', function () {
    [$company, $quote] = invoiceDiscountBeforeVat();
    $draft = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [new DraftLine('Obklad', '20', Unit::SquareMetre, 350000, 'reduced', 'said'), $lines[1]]);
    $first = DiscountedInvoices::issue($company, $draft);
    // Obě položky jsou v 12 %; montáž 10 000 nese díl 1 250, ne osminu obou dílů.
    PdfDocuments::creditNote($company, $first, [CreditNotes::quantity(2, '10')], -980000);
    $next = DiscountedInvoices::draft($company, $quote);
    $rows = array_column(DiscountedInvoices::rows($company, $next), 0);
    DiscountedInvoices::revise($company, $next, fn (array $lines) => [$lines[1]]);

    expect($rows)->toBe(['Obklad', 'Montáž', 'Sleva 1 250 Kč bez DPH'])
        ->and($first->totals['payable'])->toBe(7840000)
        ->and(DiscountedInvoices::issue($company, $next)->totals['payable'])->toBe(980000);
});

it('přejmenovaná položka slevu bez DPH neztratí: patří do dílu své sazby', function () {
    [$company, $quote] = invoiceDiscountBeforeVat();
    $draft = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [new DraftLine('Obklad koupelny', '20', Unit::SquareMetre, 350000, 'standard', 'said')]);
    $rows = DiscountedInvoices::rows($company, $draft);

    expect(array_map(fn (array $row): array => [$row[0], $row[2], $row[4]], $rows))->toBe([['Obklad koupelny', 350000, null], ['Sleva 8 750 Kč bez DPH', -875000, null]]);
});

it('sleva z celé nabídky řečená dřív snížila i cenu dílu: větší díl se odmítne, neodečte se potichu míň', function () {
    [$company, $quote] = invoiceDiscountBeforeVat([new AppliedDiscount(new AmountDiscount(1800000), new WholeQuote)]);
    $draft = DiscountedInvoices::draft($company, $quote);
    // Obklad 10 500 a montáž 10 000 − 18 000 s DPH: z obkladu zbývá základ asi 2 590, na díl 8 750 to nestačí.
    $written = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [new DraftLine('Obklad', '3', Unit::SquareMetre, 350000, 'standard', 'said'), $lines[1]]);

    expect($written->rejectionCode(''))->toBe(Discount::OVER_PRICE);
});

it('oprava sazby na faktuře po částech: každá položka nese svůj díl jednou', function () {
    [$company, $quote] = invoiceDiscountBeforeVat();
    $paid = [];
    foreach ([[1, 'standard'], [0, 'reduced'], [0, 'standard']] as [$at, $code]) {
        $draft = DiscountedInvoices::draft($company, $quote);
        DiscountedInvoices::revise($company, $draft, fn (array $lines) => [new DraftLine($lines[$at]->name, $lines[$at]->quantity, $lines[$at]->unit, $lines[$at]->unitPrice, $code, 'said')]);
        $paid[] = DiscountedInvoices::issue($company, $draft)->totals['base'];
    }

    // Montáž 10 000 − 1 250, obklad 70 000 − 8 750, obklad podruhé už bez slevy.
    expect($paid)->toBe([875000, 6125000, 7000000]);
});

it('sleva bez DPH ve dvou sazbách po stornu: vrátí se díl té sazby, ze které položka je', function () {
    [$company, $quote] = invoiceDiscountBeforeVat();
    $first = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $quote));
    PdfDocuments::creditNote($company, $first, [CreditNotes::quantity(2, '10')], -980000);
    $next = DiscountedInvoices::draft($company, $quote);
    $all = array_column(DiscountedInvoices::rows($company, $next), 0);
    DiscountedInvoices::revise($company, $next, fn (array $lines) => [$lines[1]]);

    expect($all)->toBe(['Obklad', 'Montáž', 'Sleva 1 250 Kč bez DPH'])
        ->and(DiscountedInvoices::issue($company, $next)->totals['payable'])->toBe(980000);
});

it('sleva bez DPH: koncept s vyčerpaným dílem jedné sazby se proti zápisu nezměnil a nic mu nechybí', function () {
    [$company, $quote] = invoiceDiscountBeforeVat();
    $first = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $first, fn (array $lines) => [$lines[1]]);
    DiscountedInvoices::issue($company, $first);
    $second = DiscountedInvoices::draft($company, $quote);

    expect(CompanyContext::run($company->id, fn () => DiscountsLeft::change(DocumentDrafts::load($company, $second))))->toBe(['changed' => false, 'taken' => []]);
});

it('sleva s DPH se po sazbách nedělí: celá je na první faktuře, i když je na ní jen jedna sazba', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(true, [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[1]]);
    $paid = [DiscountedInvoices::issue($company, $draft)->totals['payable']];
    $second = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $second, fn (array $lines) => [$lines[0]]);
    $paid[] = DiscountedInvoices::issue($company, $second)->totals['payable'];

    // Montáž 1 120 − 500, obklad 8 470; nabídka 9 590 − 500 = 9 090 Kč.
    expect($paid)->toBe([62000, 847000])->and(Quotes::revision($company, $quote)->totals['payable'])->toBe(909000);
});

it('sleva bez DPH: položka v sazbě, kterou nabídka nemá, z ní nic nedostane a sleva nezmizela', function () {
    $company = DiscountedInvoices::company(true);
    $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), new QuoteContent([new QuoteLine('Obklad', '20.000', Unit::SquareMetre, 350000, 'standard', 'standard', 'said', key: 1)], 'net', (string) $company->today(), null, discounts: [new AppliedDiscount(new AmountDiscount(1000000, beforeVat: true), new WholeQuote)]));
    $draft = DiscountedInvoices::draft($company, $quote);
    $lists = [];
    $both = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [...$lines, new DraftLine('Montáž', '10', Unit::Hour, 100000, 'reduced', 'said')]);
    $lists[] = array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $draft));
    $other = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[1]]);
    $lists[] = array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $draft));

    expect($lists)->toBe([[['Obklad', 350000], ['Montáž', 100000], ['Sleva 10 000 Kč bez DPH', -1000000]], [['Montáž', 100000]]])
        ->and([$both->data['dropped_discounts'], $other->data['dropped_discounts']])->toBe([[], []])
        ->and(CompanyContext::run($company->id, fn () => DiscountsLeft::change(DocumentDrafts::load($company, $draft))))->toBe(['changed' => false, 'taken' => []]);
});

it('sleva bez DPH: díl sazby větší než cena na faktuře se odmítne a díl, který mezitím dostala jiná, se podruhé nevystaví', function () {
    [$company, $quote] = invoiceDiscountBeforeVat();
    $drafts = array_map(fn (int $at): string => DiscountedInvoices::draft($company, $quote), [0, 1, 2]);
    $small = DiscountedInvoices::revise($company, $drafts[0], fn (array $lines) => [new DraftLine('Montáž', '1', Unit::Hour, 100000, 'reduced', 'said')]);
    foreach ([1, 1, 0] as $draft => $line) {
        DiscountedInvoices::revise($company, $drafts[$draft], fn (array $lines) => [$lines[$line]]);
    }
    $cards = array_map(fn (string $draft) => Issuing::action($company, $draft), $drafts);
    $results = array_map(fn ($card) => Issuing::run($company, $card), $cards);
    $change = fn (string $draft): array => CompanyContext::run($company->id, fn () => DiscountsLeft::change(DocumentDrafts::load($company, $draft)));

    expect($small->reason)->toBe('Sleva 1 250 Kč bez DPH je větší než cena 1 000 Kč, ze které se odečítá.')
        ->and([$results[0]->ok(), $results[1]->rejectionCode(''), $results[2]->ok()])->toBe([true, 'discount_already_given', true])
        ->and($results[1]->reason)->toBe('Sleva 1 250 Kč bez DPH už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám.')
        ->and($change($drafts[1])['changed'])->toBeTrue();
});

it('koncept založený před stornem první faktury slevu neztratí a karta z doby před ním se nevystaví', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $second = DiscountedInvoices::draft($company, $quote);
    $first = DiscountedInvoices::issue($company, $draft);
    // Druhý koncept se mezitím upraví, takže řádek slevy nemá.
    DiscountedInvoices::revise($company, $second, fn (array $lines) => $lines);
    $between = array_column(DiscountedInvoices::rows($company, $second), 0);
    $card = Issuing::action($company, $second);

    PdfDocuments::creditNote($company, $first);
    $stale = Issuing::run($company, $card);
    $issued = DiscountedInvoices::issue($company, $second);

    expect($between)->toBe(['Obklad', 'Montáž'])
        ->and($stale->rejectionCode(''))->toBe('total_changed')
        ->and($issued->totals['payable'])->toBe(750000)
        ->and(array_column(DiscountedInvoices::rows($company, $second), 0))->toBe(['Obklad', 'Montáž', 'Sleva 500 Kč']);
});

it('sleva rozdaná po dílech: věta u každé faktury řekne, kolik jí opravdu nese', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $first = DiscountedInvoices::issue($company, $draft);
    PdfDocuments::creditNote($company, $first, [CreditNotes::quantity(1, '20')], -656250);
    $drafts = [DiscountedInvoices::draft($company, $quote), DiscountedInvoices::draft($company, $quote)];
    $card = Issuing::action($company, $drafts[1]);
    $waiting = DiscountedInvoices::rows($company, $drafts[1])[2];
    DiscountedInvoices::issue($company, $drafts[0]);

    $refused = Issuing::run($company, $card);

    expect([$waiting[0], $waiting[2]])->toBe(['Sleva 437,50 Kč', -43750])
        ->and([$refused->rejectionCode(''), $refused->reason])->toBe(['discount_already_given', 'Sleva 62,50 Kč už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám. Sleva 437,50 Kč už je na faktuře '.DiscountedInvoices::number($company, 2).', na tuhle ji znovu nedávám.']);
});

it('faktura stornovaná celá už slevu nenese, takže ji věta nejmenuje', function () {
    [$company, $quote, $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    PdfDocuments::creditNote($company, DiscountedInvoices::issue($company, $draft));
    $drafts = [DiscountedInvoices::draft($company, $quote), DiscountedInvoices::draft($company, $quote)];
    $card = Issuing::action($company, $drafts[1]);
    DiscountedInvoices::issue($company, $drafts[0]);

    expect(Issuing::run($company, $card)->reason)->toBe('Sleva 500 Kč už je na faktuře '.DiscountedInvoices::number($company, 2).', na tuhle ji znovu nedávám.');
});

it('sleva na položku, která v konceptu není, není změna, kvůli které by se koncept přepisoval', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))]);
    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[1]]);

    expect(CompanyContext::run($company->id, fn () => DiscountsLeft::change(DocumentDrafts::load($company, $draft))))->toBe(['changed' => false, 'taken' => []]);
});

it('plátce: vrácený díl slevy s DPH dostane nová faktura a dohromady to dá nabídku', function (string $basis, int $rounding) {
    $company = DiscountedInvoices::company(true, $basis);
    $content = new QuoteContent(invoiceDiscountLines(true), $basis, (string) $company->today(), null, discounts: [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote), new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1))]);
    $quote = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content);
    $first = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $quote));
    $returned = CompanyContext::run($company->id, fn () => CreditNoteContent::of($first, [CreditNotes::quantity(1, '20')], CreditNotes::REASON, 14, $company->today()))->totals->payable;
    PdfDocuments::creditNote($company, $first, [CreditNotes::quantity(1, '20')], $returned);

    $again = DiscountedInvoices::draft($company, $quote);
    DiscountedInvoices::revise($company, $again, fn (array $lines) => [$lines[0]]);

    expect($first->totals['payable'] + $returned + DiscountedInvoices::issue($company, $again)->totals['payable'])->toBe($first->totals['payable'] - $rounding);
})->with([
    // Částku s DPH na haléř žádný základ v haléřích nedá, řádek slevy pak dá o haléř víc ({@see DiscountLines}).
    'ceny bez DPH' => ['net', 1],
    'ceny s DPH' => ['gross', 0],
]);

it('položka se slevou rozdělená na dva řádky téže faktury má slevu na obou', function (AppliedDiscount $discount, array $row, int $payable) {
    [$company, , $draft] = invoiceDiscountDraft(false, [$discount]);
    $half = new DraftLine('Obklad', '10', Unit::SquareMetre, 35000, null, 'said');

    // Montáž stojí mezi oběma řádky obkladu: dobropis z ní slevu na obklad nebere.
    $result = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$half, $lines[1], $half]);
    $invoice = DiscountedInvoices::issue($company, $draft);
    $credit = PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(1, '10')], -intdiv($payable - 100000, 2));
    PdfDocuments::creditNote($company, $invoice, [CreditNotes::quantity(2, '10')], -100000);

    expect($result->data['dropped_discounts'])->toBe([])
        ->and(array_map(fn (array $line): array => [$line[0], $line[2]], DiscountedInvoices::rows($company, $draft)))->toBe([['Obklad', 35000], ['Montáž', 10000], ['Obklad', 35000], $row])
        ->and($invoice->totals['payable'])->toBe($payable)
        ->and(array_column(DiscountedInvoices::rows($company, $credit->id), 2))->toBe([35000, intdiv($row[1], 2)]);
})->with([
    'deset procent' => [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), ['Sleva 10 % – Obklad', -70000], 730000],
    'tři stovky' => [new AppliedDiscount(new AmountDiscount(30000), new QuoteItem(1)), ['Sleva 300 Kč – Obklad', -30000], 770000],
]);

it('stejná sleva z jiné přijaté nabídky téže zakázky na první faktuře není a dá se', function () {
    $discounts = [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)];
    [$company, $quote, $draft] = invoiceDiscountDraft(false, $discounts);
    DiscountedInvoices::issue($company, $draft);
    $other = DiscountedInvoices::acceptedQuote($company, Quotes::load($company, $quote)->job_id, new QuoteContent(invoiceDiscountLines(false), 'net', (string) $company->today(), null, discounts: $discounts));

    expect(DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $other))->totals['payable'])->toBe(750000);
});

it('nabídka jiné zakázky slevy konceptu nedá', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, []);
    $other = DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), new QuoteContent(invoiceDiscountLines(false), 'net', (string) $company->today(), null, discounts: [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]));
    $lines = CompanyContext::run($company->id, fn () => DraftLines::of(Document::query()->findOrFail($draft)));

    expect(fn () => CompanyActions::run($company, new ReviseInvoiceDraft($draft, DocumentDrafts::load($company, $draft)->version, $lines, $other)))->toThrow(ModelNotFoundException::class)
        ->and(array_column(DiscountedInvoices::rows($company, $draft), 0))->toBe(['Obklad', 'Montáž']);
});

it('otisk náhledu klíče řádků nenese: karta založená před nimi platí dál', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());
    [$digest, $bare] = CompanyContext::run($company->id, function () use ($company, $draft): array {
        $content = DocumentContent::fromDraft(Document::query()->findOrFail($draft), $company->today(), Issuing::terms($company));
        $lines = array_map(fn (array $line): array => array_diff_key($line, array_flip(['line_key', 'discounted_line_key', 'discount_no', 'discount_given', 'discount_share'])), $content->lines);

        return [$content->digest(), hash('sha256', CanonicalJson::encode(['lines' => $lines, 'totals' => $content->totals->toArray(), 'price_basis' => $content->priceBasis, 'payment' => $content->payment->toArray()]))];
    });

    expect($digest)->toBe($bare);
});

it('k faktuře se slevou přibude položka: koruny zůstanou, sleva na položku se nemění a karta ukáže řádky slev', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, invoiceDiscountBoth());

    $result = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [...$lines, new DraftLine('Lišty', '1', Unit::LumpSum, 50000, 'standard', 'said')]);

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

    DiscountedInvoices::revise($company, $draft, fn (array $lines) => [...$lines, new DraftLine('Materiál', '1', Unit::LumpSum, 300000, null, 'said')]);

    expect($before)->toBe(720000)
        ->and(array_map(fn (array $row): array => [$row[0], $row[2]], DiscountedInvoices::rows($company, $draft)))->toBe([['Obklad', 35000], ['Montáž', 10000], ['Materiál', 300000], ['Sleva 10 %', -110000]])
        ->and($payable())->toBe(990000);
});

it('sleva na položku drží položku klíčem řádku: změna množství ji přepočte, zmizelá položka ji vezme s sebou', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    $more = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [new DraftLine('Obklad', '30', Unit::SquareMetre, 35000, null, 'said'), $lines[1]]);
    $rows = DiscountedInvoices::rows($company, $draft);
    $gone = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[1]]);

    expect([$more->ok(), $more->data['dropped_discounts']])->toBe([true, []])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2], $row[4]], $rows))->toBe([['Obklad', 35000, 1], ['Sleva 10 % – Obklad', -105000, null], ['Montáž', 10000, 2]])
        // Výsledek akce nese zmizelou slevu jako data bez názvu položky; slovy ji řekne nástroj (`ProposeInvoiceFromQuoteTest`).
        ->and([$gone->ok(), $gone->data['dropped_discounts']])->toEqual([true, [(new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)))->data()]])
        ->and(array_map(fn (array $row): array => [$row[0], $row[2], $row[4]], DiscountedInvoices::rows($company, $draft)))->toBe([['Montáž', 10000, 2]])
        // Koncept slevu drží dál; na dokladu bez té položky ale není.
        ->and(DocumentDrafts::load($company, $draft)->discounts)->toHaveCount(1);
});

it('úprava, po které je sleva větší než cena, se nezapíše a řekne proč', function () {
    [$company, , $draft] = invoiceDiscountDraft(false, [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $before = DiscountedInvoices::rows($company, $draft);

    $result = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [new DraftLine('Obklad', '1', Unit::SquareMetre, 30000, null, 'said')]);

    expect([$result->ok(), $result->rejectionCode(''), $result->reason])->toBe([false, 'discount_over_price', 'Sleva 500 Kč je větší než cena 300 Kč, ze které se odečítá.'])
        ->and(DiscountedInvoices::rows($company, $draft))->toBe($before);
});

it('odhad sazby zůstane u své položky i za řádkem slevy; řádek slevy odhad nemá', function () {
    [$company, , $draft] = invoiceDiscountDraft(true, [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))]);

    $result = DiscountedInvoices::revise($company, $draft, fn (array $lines) => [$lines[0], new DraftLine('Montáž', '10', Unit::Hour, 10000, 'reduced', 'said', vatEstimated: true)]);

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
