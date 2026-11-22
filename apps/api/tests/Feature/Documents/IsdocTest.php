<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenTotals;

/*
 * ISDOC 6.0.2 ze snímku vystaveného dokladu (#270). Golden XML v `tests/Fixtures/Isdoc` je ručně zkontrolovaný
 * zápis golden fixtures součtů; UUID dokladu se v něm nahrazuje nulami, protože vzniká s konceptem.
 *
 * Schéma `tests/Fixtures/Isdoc/schema` je oficiální XSD ISDOC 6.0.2 (`isdoc-invoice-6.0.2.xsd`
 * a `isdoc-core-6.0.2.xsd`) z https://github.com/isdoc/schema, commit 01da93d86911ff8dfde35443183f8f458f9d280d
 * (2022-01-18), beze změny. Licence je v hlavičce souborů: volné užití, kopírování a šíření s ponecháním
 * copyrightu (© MVČR, ICT UNIE, SPIS). Používá se jen v testech (rozhodnutí zakladatele 22. 11. 2026 v #270).
 */

const ISDOC_FIXTURES = __DIR__.'/../../Fixtures/Isdoc';

/** Okamžik vystavení golden dokladů: 5. 11. 2026 10:00 v Praze. */
const ISDOC_ISSUED_AT = '2026-11-05T09:00:00Z';

/**
 * Vystaví koncept `$id` skutečným `Issuance` s obsahem z golden fixture součtů `$fixture`.
 *
 * @param  array<string, mixed>  $input  vstup golden fixture (`GoldenTotals`)
 */
function issueGolden(Company $company, string $id, array $input, string $issuedAt = ISDOC_ISSUED_AT): Document
{
    /** @var list<array{description: string, quantity: string, unit: string, unit_price: int, vat_mode: string, vat_code: string|null}> $lines */
    $lines = $input['lines'];
    $totals = GoldenTotals::compute($input);
    $content = new DocumentContent(array_map(fn (array $line, int $index) => [
        'name' => $line['description'],
        'quantity' => $line['quantity'],
        'unit' => $line['unit'],
        'unit_price' => $line['unit_price'],
        'vat_code' => $line['vat_code'],
        'vat_mode' => $line['vat_mode'],
        'vat_rate_bp' => $totals->lines[$index]['vat_rate_bp'],
        'origin' => 'said',
        'price_list_item_id' => null,
    ], $lines, array_keys($lines)), $totals, (string) $input['price_basis'], LocalDate::fromString((string) $input['taxable_date']), new PaymentTerms(PaymentMethod::from((string) $input['payment_method'])));

    CompanyActions::run($company, new readonly class($id, $content, $issuedAt) implements Action, Free
    {
        public function __construct(private string $documentId, private DocumentContent $content, private string $issuedAt) {}

        public function handle(ActionContext $context): array
        {
            return Issuance::issue($context, LockedAggregate::find(Document::class, $this->documentId), $this->content, CarbonImmutable::parse($this->issuedAt));
        }
    });

    return DocumentDrafts::load($company, $id);
}

/** Firma s údaji pro doklady; plátce s DIČ. */
function isdocCompany(bool $vatPayer): Company
{
    $company = Companies::create('Hájek podlahy');
    CompanyActions::run($company, new RunStatement(
        "update companies set ico = '12345678', dic = ?, vat_payer = ?, address_street = 'Dlouhá', address_building_number = '12', address_city = 'Praha', address_postal_code = '11000', address_country = 'CZ' where id = ?",
        [$vatPayer ? 'CZ12345678' : null, $vatPayer, $company->id],
    ));

    return $company;
}

function isdoc(Company $company, Document $document): string
{
    return CompanyContext::run($company->id, fn () => IsdocWriter::write($document));
}

/** ISDOC s UUID dokladu nahrazeným nulami, jak je v golden XML. */
function isdocGolden(Company $company, Document $document): string
{
    return str_replace(strtoupper($document->id), '00000000-0000-0000-0000-000000000000', isdoc($company, $document));
}

function validIsdoc(string $xml): bool
{
    $dom = new DOMDocument;
    $dom->loadXML($xml);

    return $dom->schemaValidate(ISDOC_FIXTURES.'/schema/isdoc-invoice-6.0.2.xsd');
}

it('dá golden ISDOC ze snímku a ten projde oficiálním XSD 6.0.2', function (string $fixture, bool $vatPayer, string $golden) {
    $company = isdocCompany($vatPayer);
    $document = issueGolden($company, DocumentDrafts::create($company), GoldenTotals::all()[$fixture]['input']);
    $xml = isdocGolden($company, $document);

    expect($xml)->toBe(file_get_contents(ISDOC_FIXTURES."/{$golden}.xml"))
        ->and(validIsdoc($xml))->toBeTrue();
})->with([
    'plátce, 21 % a 12 % s rozpočtem haléřů' => ['payer-net-split', true, 'payer-net-split'],
    'neplátce s hotovostním zaokrouhlením' => ['cash', false, 'non-payer-cash'],
]);

/**
 * Doklad § 92e v paměti, bez `Issuance`: vystavení ho bez DIČ odběratele odmítne (`buyer_vat_id_missing`) a snímek
 * odběratele DIČ zatím nenese (TODO(#48)). Položky jsou v konceptu, řada vznikne skutečným vystavením jiného
 * dokladu; stav, číslo, dny, součty a strany dostane jen model v paměti, nic se neukládá.
 *
 * @param  array<string, mixed>  $input  vstup golden fixture (`GoldenTotals`)
 */
function inMemoryIssued(Company $company, array $input): Document
{
    /** @var list<array{description: string, quantity: string, unit: string, unit_price: int, vat_mode: string, vat_code: string|null}> $lines */
    $lines = $input['lines'];
    $totals = GoldenTotals::compute($input);
    $id = DocumentDrafts::create($company);
    foreach ($lines as $index => $line) {
        CompanyActions::run($company, new RunStatement(
            "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_code, vat_mode, vat_rate_bp, origin) values (gen_random_uuid(), ?, ?, ?, ?, ?, ?, ?, 'CZK', ?, ?, ?, 'said')",
            [$company->id, $id, $index + 1, $line['description'], $line['quantity'], $line['unit'], $line['unit_price'], $line['vat_code'], $line['vat_mode'], $totals->lines[$index]['vat_rate_bp']],
        ));
    }
    DocumentDrafts::take($company);
    $document = DocumentDrafts::load($company, $id);
    $document->forceFill([
        'state' => Document::ISSUED,
        'series_id' => CompanyContext::run($company->id, fn () => DB::table('number_series')->value('id')),
        'number' => 1,
        'issued_at' => CarbonImmutable::parse(ISDOC_ISSUED_AT),
        'issue_date' => '2026-11-05',
        'taxable_date' => (string) $input['taxable_date'],
        'price_basis' => (string) $input['price_basis'],
        'totals' => $totals->toArray(),
        'supplier_snapshot' => CompanyContext::run($company->id, fn () => Parties::supplier(Company::current())),
        'buyer_snapshot' => ['name' => 'Jan Novák', 'dic' => 'CZ87654321'],
    ]);

    return $document;
}

it('§ 92e: golden ISDOC s kódem přenesení 4 projde oficiálním XSD 6.0.2', function () {
    $this->travelTo(ISDOC_ISSUED_AT);
    $company = isdocCompany(true);
    $xml = isdocGolden($company, inMemoryIssued($company, GoldenTotals::all()['reverse-charge-92e']['input']));

    // TODO(#48): DIČ odběratele zatím ISDOC nezapisuje (`IsdocWriter::buyer()`), golden je bez `PartyTaxScheme` odběratele.
    expect($xml)->toBe(file_get_contents(ISDOC_FIXTURES.'/reverse-charge-92e.xml'))
        ->and(validIsdoc($xml))->toBeTrue();
});

it('ceny s DPH: DPH shora, částky položky ze snímku a jednotková cena bez DPH', function () {
    $company = isdocCompany(true);
    $xml = isdoc($company, issueGolden($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-gross']['input']));
    $line = simplexml_load_string($xml)->InvoiceLines->InvoiceLine;

    expect([
        (string) $line->ClassifiedTaxCategory->VATCalculationMethod,
        (string) $line->LineExtensionAmount,
        (string) $line->LineExtensionTaxAmount,
        (string) $line->LineExtensionAmountTaxInclusive,
        (string) $line->UnitPrice,
        (string) $line->UnitPriceTaxInclusive,
    ])->toBe(['1', '6611.57', '1388.43', '8000.00', '330.58', '400.00'])
        ->and(validIsdoc($xml))->toBeTrue();
});

it('opakovaný zápis dá týž ISDOC se stejným UUID, i po novém načtení dokladu', function () {
    $company = isdocCompany(true);
    $id = DocumentDrafts::create($company);
    $first = isdoc($company, issueGolden($company, $id, GoldenTotals::all()['payer-net-split']['input']));
    $again = isdoc($company, DocumentDrafts::load($company, $id));

    expect($again)->toBe($first)
        ->and(simplexml_load_string($first)->UUID ?? null)->toEqual(strtoupper($id));
});

it('jednotka položky je kód dokladu jednotky, i KMT, XPK a XRO', function () {
    $company = isdocCompany(false);
    $input = GoldenTotals::all()['non-payer']['input'];
    $input['lines'] = array_map(fn (Unit $unit) => [...$input['lines'][0], 'unit' => $unit->value], Unit::cases());
    $xml = isdoc($company, issueGolden($company, DocumentDrafts::create($company), $input));
    $codes = array_map(fn (SimpleXMLElement $quantity) => (string) $quantity['unitCode'], simplexml_load_string($xml)->xpath('//*[local-name()="InvoicedQuantity"]') ?: []);

    expect($codes)->toBe(array_map(fn (Unit $unit) => $unit->documentCode(), Unit::cases()))
        ->and($codes)->toContain('KMT', 'XPK', 'XRO')
        ->and(validIsdoc($xml))->toBeTrue();
});

it('dobropis: golden ISDOC typu 2 s číslem s předponou D, záporné částky a XSD', function () {
    $company = isdocCompany(false);
    $invoice = DocumentDrafts::create($company);
    DocumentDrafts::issue($company, $invoice);
    $credit = DocumentDrafts::create($company, CreditNoteType::NAME, DocumentDrafts::load($company, $invoice)->job_id, $invoice);
    $xml = isdocGolden($company, issueGolden($company, $credit, GoldenTotals::all()['credit-note']['input']));
    $doc = simplexml_load_string($xml);

    expect($xml)->toBe(file_get_contents(ISDOC_FIXTURES.'/credit-note.xml'))
        ->and(validIsdoc($xml))->toBeTrue()
        ->and([(string) $doc->DocumentType, (string) $doc->ID])->toBe(['2', 'D2026000001'])
        ->and([
            (string) $doc->InvoiceLines->InvoiceLine->InvoicedQuantity,
            (string) $doc->InvoiceLines->InvoiceLine->LineExtensionAmount,
            (string) $doc->InvoiceLines->InvoiceLine->UnitPrice,
            (string) $doc->TaxTotal->TaxSubTotal->TaxableAmount,
            (string) $doc->LegalMonetaryTotal->PayableAmount,
        ])->toBe(['-1.000', '-650.00', '650.00', '-650.00', '-650.00']);
});

it('den vystavení je ze snímku: místní den vystavení ve 23:30Z a změna pásma firmy ISDOC nezmění', function () {
    $company = isdocCompany(true);
    // 4. 11. ve 23:30 UTC je v Praze už 5. 11.
    $document = issueGolden($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-net-split']['input'], '2026-11-04T23:30:00Z');
    $before = isdoc($company, $document);

    CompanyActions::run($company, new SetRawTimezone('UTC'));

    expect((string) simplexml_load_string($before)->IssueDate)->toBe('2026-11-05')
        ->and(isdoc($company, DocumentDrafts::load($company, $document->id)))->toBe($before);
});

it('řídicí znaky, které XML 1.0 nedovoluje, z textu vypadnou a ISDOC je well-formed a validní', function () {
    $company = isdocCompany(false);
    $input = GoldenTotals::all()['non-payer']['input'];
    $input['lines'][0]['description'] = "Pokládka\x0B vinylu\x01\tvčetně lišt";
    $xml = isdoc($company, issueGolden($company, DocumentDrafts::create($company), $input));
    $dom = new DOMDocument;

    expect($dom->loadXML($xml))->toBeTrue()
        ->and(validIsdoc($xml))->toBeTrue()
        ->and((string) simplexml_load_string($xml)->InvoiceLines->InvoiceLine->Item->Description)->toBe("Pokládka vinylu\tvčetně lišt");
});

it('poškozený snímek součtů je chyba, ne tichý doklad', function (Closure $damage, string $message) {
    $company = isdocCompany(true);
    $document = issueGolden($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-net-split']['input']);
    $document->totals = $damage($document->totals ?? []);

    expect(fn () => isdoc($company, $document))->toThrow(LogicException::class, $message);
})->with([
    'chybí částky položky' => [fn (array $totals) => [...$totals, 'lines' => array_slice($totals['lines'], 1)], 'nemá částky ke všem položkám'],
    'sazba položky bez hodnoty' => [fn (array $totals) => [...$totals, 'lines' => [[...$totals['lines'][0], 'vat_rate_bp' => null], ...array_slice($totals['lines'], 1)]], 'Sazba'],
]);

it('z konceptu ISDOC nevznikne', function () {
    $company = isdocCompany(false);
    $draft = DocumentDrafts::load($company, DocumentDrafts::create($company));

    expect(fn () => isdoc($company, $draft))->toThrow(LogicException::class, 'vystaveného');
});
