<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Documents\Issuing;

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

it('dá golden ISDOC ze snímku a ten projde oficiálním XSD 6.0.2', function (string $fixture, bool $vatPayer, bool $business, string $golden) {
    $company = GoldenDocuments::company($vatPayer);
    $id = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $id, $business);
    $xml = isdocGolden($company, GoldenDocuments::issue($company, $id, GoldenTotals::all()[$fixture]['input']));

    expect($xml)->toBe(file_get_contents(ISDOC_FIXTURES."/{$golden}.xml"))
        ->and(validIsdoc($xml))->toBeTrue();
})->with([
    'plátce, 21 % a 12 % s rozpočtem haléřů, odběratel firma' => ['payer-net-split', true, true, 'payer-net-split'],
    'neplátce s hotovostním zaokrouhlením, odběratel soukromá osoba' => ['cash', false, false, 'non-payer-cash'],
    // Vystavení doklad § 92e bez DIČ odběratele odmítne; odběratel firma ho má.
    '§ 92e s kódem přenesení 4' => ['reverse-charge-92e', true, true, 'reverse-charge-92e'],
]);

it('odběratel: IČO, adresa a DIČ ze snímku; soukromá osoba bez IČO a bez PartyTaxScheme', function (bool $business, array $expected) {
    $company = GoldenDocuments::company(true);
    $id = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $id, $business);
    $party = simplexml_load_string(isdoc($company, GoldenDocuments::issue($company, $id, GoldenTotals::all()['payer-net-split']['input'])))->AccountingCustomerParty->Party;

    expect([
        (string) $party->PartyIdentification->ID,
        (string) $party->PostalAddress->StreetName,
        (string) $party->PostalAddress->BuildingNumber,
        (string) $party->PostalAddress->CityName,
        (string) $party->PostalAddress->PostalZone,
        (string) $party->PostalAddress->Country->IdentificationCode,
        isset($party->PartyTaxScheme) ? (string) $party->PartyTaxScheme->CompanyID : null,
    ])->toBe($expected);
})->with([
    'firma' => [true, ['08812349', 'Lipová', '1522/53a', 'Hradec Králové', '50002', 'CZ', 'CZ08812349']],
    'soukromá osoba' => [false, ['', 'Okružní', '5', 'Brno', '60200', 'CZ', null]],
]);

it('ceny s DPH: DPH shora, částky položky ze snímku a jednotková cena bez DPH', function () {
    $company = GoldenDocuments::company(true);
    $xml = isdoc($company, GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-gross']['input']));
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
    $company = GoldenDocuments::company(true);
    $id = DocumentDrafts::create($company);
    $first = isdoc($company, GoldenDocuments::issue($company, $id, GoldenTotals::all()['payer-net-split']['input']));
    $again = isdoc($company, DocumentDrafts::load($company, $id));

    expect($again)->toBe($first)
        ->and(simplexml_load_string($first)->UUID ?? null)->toEqual(strtoupper($id));
});

it('jednotka položky je kód dokladu jednotky, i KMT, XPK a XRO', function () {
    $company = GoldenDocuments::company(false);
    $input = GoldenTotals::all()['non-payer']['input'];
    $input['lines'] = array_map(fn (Unit $unit) => [...$input['lines'][0], 'unit' => $unit->value], Unit::cases());
    $xml = isdoc($company, GoldenDocuments::issue($company, DocumentDrafts::create($company), $input));
    $codes = array_map(fn (SimpleXMLElement $quantity) => (string) $quantity['unitCode'], simplexml_load_string($xml)->xpath('//*[local-name()="InvoicedQuantity"]') ?: []);

    expect($codes)->toBe(array_map(fn (Unit $unit) => $unit->documentCode(), Unit::cases()))
        ->and($codes)->toContain('KMT', 'XPK', 'XRO')
        ->and(validIsdoc($xml))->toBeTrue();
});

it('dobropis: golden ISDOC typu 2 s číslem s předponou D, odkazem na fakturu, záporné částky a XSD', function () {
    $company = GoldenDocuments::company(false);
    $invoice = DocumentDrafts::create($company);
    GoldenDocuments::issue($company, $invoice, GoldenTotals::all()['non-payer']['input']);
    $credit = DocumentDrafts::create($company, CreditNoteType::NAME, DocumentDrafts::load($company, $invoice)->job_id, $invoice);
    // UUID opravované faktury je v golden XML jedničkami.
    $xml = str_replace(strtoupper($invoice), '11111111-1111-1111-1111-111111111111', isdocGolden($company, GoldenDocuments::issue($company, $credit, GoldenTotals::all()['credit-note']['input'])));
    $doc = simplexml_load_string($xml);
    $reference = $doc->OriginalDocumentReferences->OriginalDocumentReference;

    expect($xml)->toBe(file_get_contents(ISDOC_FIXTURES.'/credit-note.xml'))
        ->and(validIsdoc($xml))->toBeTrue()
        ->and([(string) $doc->DocumentType, (string) $doc->ID])->toBe(['2', 'D2026000001'])
        // Odkaz na opravovanou fakturu (#54): její číslo, den vystavení a UUID.
        ->and([(string) $reference->ID, (string) $reference->IssueDate, (string) $reference->UUID])->toBe(['2026000001', '2026-11-05', '11111111-1111-1111-1111-111111111111'])
        ->and([
            (string) $doc->InvoiceLines->InvoiceLine->InvoicedQuantity,
            (string) $doc->InvoiceLines->InvoiceLine->LineExtensionAmount,
            (string) $doc->InvoiceLines->InvoiceLine->UnitPrice,
            (string) $doc->TaxTotal->TaxSubTotal->TaxableAmount,
            (string) $doc->LegalMonetaryTotal->PayableAmount,
        ])->toBe(['-1.000', '-650.00', '650.00', '-650.00', '-650.00']);
});

it('ISDOC dobropisu nese důvod opravy v poznámce hlavičky (§ 45 ZDPH), faktura ne', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    $credit = CreditNotes::draft($company, $invoice);
    expect(CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, ' Účtováno o <hodinu> víc. '))->ok())->toBeTrue();
    $xml = isdoc($company, DocumentDrafts::load($company, $credit));

    expect(validIsdoc($xml))->toBeTrue()
        ->and((string) simplexml_load_string($xml)->Note)->toStartWith('Důvod opravy: Účtováno o <hodinu> víc.')
        ->and((string) simplexml_load_string(isdoc($company, DocumentDrafts::load($company, $invoice)))->Note)->not->toContain('Důvod opravy');
});

it('ISDOC dobropisu s poznámkou DPH: důvod opravy na vlastním řádku a poznámka režimu za ním', function () {
    $company = GoldenDocuments::company(true);
    $invoice = DocumentDrafts::create($company);
    // § 92e potřebuje DIČ odběratele; odběratel firma ho má.
    GoldenDocuments::billedBuyer($company, $invoice);
    GoldenDocuments::issue($company, $invoice, GoldenTotals::all()['reverse-charge-92e']['input']);
    $credit = CreditNotes::draft($company, $invoice);
    expect(CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(1, '1')], -35000, 'Reklamace dlažby'))->ok())->toBeTrue();
    $xml = isdoc($company, DocumentDrafts::load($company, $credit));

    expect(validIsdoc($xml))->toBeTrue()
        ->and((string) simplexml_load_string($xml)->Note)->toBe("Důvod opravy: Reklamace dlažby\nDaň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).");
});

it('den vystavení je ze snímku: místní den vystavení ve 23:30Z a změna pásma firmy ISDOC nezmění', function () {
    $company = GoldenDocuments::company(true);
    // 4. 11. ve 23:30 UTC je v Praze už 5. 11.
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-net-split']['input'], '2026-11-04T23:30:00Z');
    $before = isdoc($company, $document);

    CompanyActions::run($company, new SetRawTimezone('UTC'));

    expect((string) simplexml_load_string($before)->IssueDate)->toBe('2026-11-05')
        ->and(isdoc($company, DocumentDrafts::load($company, $document->id)))->toBe($before);
});

it('řídicí znaky, které XML 1.0 nedovoluje, z textu vypadnou a ISDOC je well-formed a validní', function () {
    $company = GoldenDocuments::company(false);
    $input = GoldenTotals::all()['non-payer']['input'];
    $input['lines'][0]['description'] = "Pokládka\x0B vinylu\x01\tvčetně lišt";
    $xml = isdoc($company, GoldenDocuments::issue($company, DocumentDrafts::create($company), $input));
    $dom = new DOMDocument;

    expect($dom->loadXML($xml))->toBeTrue()
        ->and(validIsdoc($xml))->toBeTrue()
        ->and((string) simplexml_load_string($xml)->InvoiceLines->InvoiceLine->Item->Description)->toBe("Pokládka vinylu\tvčetně lišt");
});

it('poškozený snímek součtů je chyba, ne tichý doklad', function (Closure $damage, string $message) {
    $company = GoldenDocuments::company(true);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-net-split']['input']);
    $document->totals = $damage($document->totals ?? []);

    expect(fn () => isdoc($company, $document))->toThrow(LogicException::class, $message);
})->with([
    'chybí částky položky' => [fn (array $totals) => [...$totals, 'lines' => array_slice($totals['lines'], 1)], 'nemá částky ke všem položkám'],
    'sazba položky bez hodnoty' => [fn (array $totals) => [...$totals, 'lines' => [[...$totals['lines'][0], 'vat_rate_bp' => null], ...array_slice($totals['lines'], 1)]], 'Sazba'],
]);

it('z konceptu ISDOC nevznikne', function () {
    $company = GoldenDocuments::company(false);
    $draft = DocumentDrafts::load($company, DocumentDrafts::create($company));

    expect(fn () => isdoc($company, $draft))->toThrow(LogicException::class, 'vystaveného');
});

it('platba: hotovost bez účtu má jen částku a kód 10, bez detailu, který schéma bez účtu nedovolí', function () {
    $company = GoldenDocuments::company(false);
    $xml = isdoc($company, GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['cash']['input'], account: null));
    $payment = simplexml_load_string($xml)->PaymentMeans->Payment;

    expect([(string) $payment->PaidAmount, (string) $payment->PaymentMeansCode, isset($payment->Details)])->toBe(['15130.00', '10', false])
        ->and(validIsdoc($xml))->toBeTrue();
});

it('platba: účet bez předčíslí má v ISDOC číslo bez pomlčky a dokument projde XSD', function () {
    $company = GoldenDocuments::company(true);
    $account = ['number' => '123/0600', 'iban' => Issuing::OTHER_IBAN];
    $xml = isdoc($company, GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['payer-net-split']['input'], account: $account));
    $details = simplexml_load_string($xml)->PaymentMeans->Payment->Details;

    expect([(string) $details->ID, (string) $details->BankCode, (string) $details->IBAN])->toBe(['123', '0600', Issuing::OTHER_IBAN])
        ->and(str_contains($xml, '<ID>123</ID>'))->toBeTrue()
        ->and(validIsdoc($xml))->toBeTrue();
});
