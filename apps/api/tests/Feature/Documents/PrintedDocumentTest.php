<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Printing\PrintedDocument;
use App\Domain\Documents\Printing\PrintedLines;
use App\Domain\Documents\Printing\PrintedParty;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;

/*
 * Data tištěného dokladu ze snímku vystavení (#1449). Golden JSON `tests/Fixtures/Printing/printed-documents.json`
 * je ručně zkontrolovaný tisk golden fixtures součtů ({@see GoldenTotals}) vystavených přes {@see GoldenDocuments}.
 */

const PRINTED_GOLDEN = __DIR__.'/../../Fixtures/Printing/printed-documents.json';

/** @return array<string, mixed> */
function printed(Company $company, Document $document): array
{
    return CompanyContext::run($company->id, fn () => PrintedDocument::of($document));
}

/** Vystavený golden doklad `$fixture`; `$business` určí, zda je odběratel firma s IČO a DIČ. */
function printedGoldenDocument(string $fixture, bool $vatPayer, bool $business): array
{
    $company = GoldenDocuments::company($vatPayer);
    $id = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $id, $business);

    return [$company, GoldenDocuments::issue($company, $id, GoldenTotals::all()[$fixture]['input'])];
}

/** Tisk se shoduje s ISDOC téhož dokladu: číslo, VS, součty, k úhradě, DPH celkem a řádky rekapitulace po sazbách. */
function expectPrintedMatchesIsdoc(Company $company, Document $document): void
{
    $printed = printed($company, $document);
    $isdoc = simplexml_load_string(CompanyContext::run($company->id, fn () => IsdocWriter::write($document)));
    $cents = fn (SimpleXMLElement $amount): int => (int) round((float) (string) $amount * 100);
    $money = fn (SimpleXMLElement $amount): string => Typeset::number(SpokenAmount::of($cents($amount)));
    $number = fn (SimpleXMLElement $amount): string => Typeset::number(SpokenAmount::number($cents($amount)));
    $vatPayer = $printed['recap'] !== [];
    $recap = [];
    foreach ($isdoc->TaxTotal->TaxSubTotal as $row) {
        $taxed = $vatPayer && $row->TaxCategory->LocalReverseChargeFlag->__toString() === 'false';
        $recap[] = [$number($row->TaxableAmount), $taxed ? $number($row->TaxAmount) : null, $number($row->TaxInclusiveAmount)];
    }
    // Základ a DPH se tisknou jen u dokladu s aspoň jedním zdaněným řádkem rekapitulace.
    $taxed = array_filter($recap, fn (array $row) => $row[1] !== null) !== [];

    expect($printed['number'])->toBe((string) $isdoc->ID)
        // VS se tiskne jen s účtem (platba na účet a typ dokladu, který platební údaje tiskne).
        ->and($printed['payment']['variable_symbol'])->toBe($printed['payment']['account'] === null ? null : (string) $isdoc->PaymentMeans->Payment->Details->VariableSymbol)
        ->and($printed['sums']['total'] ?? $printed['payment']['payable'])->toBe($money($isdoc->LegalMonetaryTotal->TaxInclusiveAmount))
        ->and($printed['sums']['total'])->not->toBe($printed['payment']['payable'])
        ->and($printed['sums']['base'])->toBe($taxed ? $money($isdoc->LegalMonetaryTotal->TaxExclusiveAmount) : null)
        ->and($printed['sums']['vat'])->toBe($taxed ? $money($isdoc->TaxTotal->TaxAmount) : null)
        ->and($printed['payment']['payable'])->toBe($money($isdoc->LegalMonetaryTotal->PayableAmount))
        ->and(array_map(fn (array $row) => [$row['base'], $row['vat'], $row['total']], $printed['recap']))->toBe($vatPayer ? $recap : []);
}

it('dá golden tisk ze snímku vystavení', function (string $fixture, bool $vatPayer, bool $business) {
    [$company, $document] = printedGoldenDocument($fixture, $vatPayer, $business);
    $golden = json_decode((string) file_get_contents(PRINTED_GOLDEN), true, flags: JSON_THROW_ON_ERROR);

    expect(printed($company, $document))->toBe($golden[$fixture]);
})->with([
    'neplátce převodem, odběratel soukromá osoba' => ['non-payer', false, false],
    'neplátce v hotovosti se zaokrouhlením' => ['cash', false, false],
    'plátce, ceny bez DPH, dvě sazby, odběratel firma' => ['payer-net-split', true, true],
    'plátce, ceny s DPH' => ['payer-gross', true, true],
    '§ 92e' => ['reverse-charge-92e', true, true],
]);

it('neplátce: titul bez daňového dokladu, poznámka neplátce, bez DIČ a bez rekapitulace; plátce naopak', function (bool $vatPayer) {
    [$company, $document] = printedGoldenDocument($vatPayer ? 'payer-net-split' : 'non-payer', $vatPayer, false);
    $printed = printed($company, $document);

    expect($printed['title'])->toBe($vatPayer ? 'Faktura – daňový doklad' : 'Faktura')
        ->and($printed['subtitle'])->toBe($vatPayer ? null : PrintedDocument::NON_PAYER_SUBTITLE)
        ->and($printed['supplier']['vat_status'])->toBe($vatPayer ? null : PrintedDocument::NON_PAYER_SUPPLIER)
        ->and($printed['supplier']['dic'])->toBe($vatPayer ? 'CZ12345678' : null)
        ->and(in_array(PrintedDocument::NON_PAYER_NOTICE, $printed['notices'], true))->toBe(! $vatPayer)
        ->and($printed['recap'] !== [])->toBe($vatPayer)
        ->and($printed['dates']['taxable'])->toBe('5.'.Typeset::SPACE.'11.'.Typeset::SPACE.'2026');
})->with(['neplátce' => false, 'plátce' => true]);

it('neplátce nenese žádné pole DPH: sazbu, základ, daň ani cenu bez DPH v položkách a součtech', function (string $fixture) {
    [$company, $document] = printedGoldenDocument($fixture, false, false);
    $printed = printed($company, $document);
    $taxFields = fn (array $line): array => array_intersect_key($line, array_flip(['unit_price_net', 'vat_rate', 'base', 'vat']));

    expect(array_map($taxFields, $printed['lines']))->each->toBe(['unit_price_net' => null, 'vat_rate' => null, 'base' => null, 'vat' => null])
        ->and([$printed['sums']['base'], $printed['sums']['vat']])->toBe([null, null])
        ->and($printed['recap'])->toBe([]);
})->with(['převodem' => 'non-payer', 'hotově' => 'cash']);

it('řádek Celkem se tiskne jen tehdy, když se liší od částky k úhradě, tedy u zaokrouhlené hotovosti', function (string $fixture, bool $printsTotal) {
    [$company, $document] = printedGoldenDocument($fixture, false, false);
    $printed = printed($company, $document);

    expect($printed['sums']['total'] !== null)->toBe($printsTotal)
        ->and($printed['sums']['total'])->not->toBe($printed['payment']['payable']);
})->with(['převodem' => ['non-payer', false], 'hotově' => ['cash', true]]);

it('hotovost: jen „hotově“ bez účtu a VS, i když má snímek výchozí účet firmy; zaokrouhlení samostatným řádkem', function () {
    $company = GoldenDocuments::company(false);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['cash']['input']);
    $printed = printed($company, $document);

    expect($document->supplier_snapshot['bank_account'] ?? null)->not->toBeNull()
        ->and($printed['payment'])->toBe(['method' => 'hotově', 'account' => null, 'variable_symbol' => null, 'payable' => Typeset::number('15 130 Kč'), 'label' => 'Celkem k úhradě'])
        ->and($printed['sums']['cash_rounding'])->toBe(Typeset::MINUS.'0,40'.Typeset::SPACE.'Kč');
});

it('§ 92e nese větu o přenesení daňové povinnosti a sazbu ani daň netiskne', function () {
    [$company, $document] = printedGoldenDocument('reverse-charge-92e', true, true);
    $printed = printed($company, $document);

    expect($printed['notices'])->toBe(['Daň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).'])
        ->and([$printed['lines'][0]['vat_rate'], $printed['lines'][0]['vat']])->toBe([null, null])
        ->and($printed['recap'])->toBe([['label' => 'přenesená daňová povinnost', 'vat_rate' => null, 'base' => Typeset::number('7 000'), 'vat' => null, 'total' => Typeset::number('7 000')]]);
});

it('dva režimy bez daně dají dva rozlišené řádky rekapitulace, ne dvakrát „0 %“', function () {
    $input = GoldenTotals::all()['reverse-charge-92e']['input'];
    $input['lines'][] = ['description' => 'Školení obsluhy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 100000, 'vat_mode' => 'exempt', 'vat_code' => null];
    $company = GoldenDocuments::company(true);
    $id = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $id);
    $document = GoldenDocuments::issue($company, $id, $input);

    expect(array_map(fn (array $row) => [$row['label'], $row['vat_rate'], $row['vat']], printed($company, $document)['recap']))
        ->toEqualCanonicalizing([['přenesená daňová povinnost', null, null], ['osvobozeno od DPH', null, null]]);
});

it('tisk a ISDOC téhož dokladu mají stejné číslo, VS, částky a DPH po sazbách', function (string $fixture, bool $vatPayer) {
    [$company, $document] = printedGoldenDocument($fixture, $vatPayer, true);

    expectPrintedMatchesIsdoc($company, $document);
})->with([
    'neplátce' => ['non-payer', false],
    'plátce, dvě sazby' => ['payer-net-split', true],
    '§ 92e' => ['reverse-charge-92e', true],
]);

it('dobropis: titul podle plátce, záporné částky s „−“ a shoda s ISDOC', function (bool $vatPayer, string $title, string $payable) {
    $company = GoldenDocuments::company($vatPayer);
    $input = $vatPayer ? GoldenTotals::all()['payer-net-split']['input'] : CreditNotes::INVOICE;
    $invoice = CreditNotes::invoice($company, $input);
    $corrections = $vatPayer ? array_map(fn (int $line) => CreditNotes::quantity($line + 1, $input['lines'][$line]['quantity']), array_keys($input['lines'])) : [CreditNotes::quantity(2, '1')];
    $result = CreditNotes::issue($company, $invoice, $corrections, $vatPayer ? -842345 : -65000);
    $credit = DocumentDrafts::load($company, (string) $result->data['document_id']);
    $printed = printed($company, $credit);

    expect($printed['title'])->toBe($title)
        ->and($printed['number'])->toBe(CompanyContext::run($company->id, fn () => IssuedPayment::of($credit)->documentNumber))
        ->and($printed['number'])->not->toBe(printed($company, DocumentDrafts::load($company, $invoice))['number'])
        ->and($printed['payment']['payable'])->toBe(Typeset::number($payable))
        ->and($printed['sums']['total'])->toBeNull()
        ->and($printed['payment'])->toMatchArray(['method' => 'převodem', 'account' => null, 'variable_symbol' => null, 'label' => 'Částka dobropisu'])
        ->and($printed['correction'])->toBe(['reference' => 'Opravuje fakturu č. 2026000001 ze dne '.Typeset::number('5. 11. 2026'), 'reason' => CreditNotes::REASON])
        ->and($printed['lines'])->each(fn ($line) => $line->quantity->toStartWith(Typeset::MINUS)->total->toStartWith(Typeset::MINUS));
    expectPrintedMatchesIsdoc($company, $credit);
})->with([
    'neplátce' => [false, 'Dobropis', '-650 Kč'],
    'plátce' => [true, 'Dobropis – opravný daňový doklad', '-8 423,45 Kč'],
]);

it('pozdější změna firmy ani zákazníka tisk vystaveného dokladu nezmění', function () {
    [$company, $document] = printedGoldenDocument('payer-net-split', true, true);
    $before = printed($company, $document);

    CompanyActions::run($company, new RunStatement("update companies set name = 'Jiná firma', address_city = 'Brno', dic = 'CZ99999999' where id = ?", [$company->id]));
    GoldenDocuments::billedBuyer($company, $document->id, false);

    expect(printed($company, DocumentDrafts::load($company, $document->id)))->toBe($before);
});

it('koncept se netiskne', function () {
    $company = GoldenDocuments::company(true);

    expect(fn () => printed($company, DocumentDrafts::load($company, DocumentDrafts::create($company))))
        ->toThrow(LogicException::class, 'Tisk vzniká jen z vystaveného dokladu.');
});

it('sazba v procentech celými čísly a nezlomitelně: 21 %, 12,5 %, 12,05 %', function (int $basisPoints, string $rate) {
    $line = ['amount' => 100, 'vat_rate_bp' => $basisPoints, 'base' => 100, 'vat' => 21, 'total' => 121, 'unit_price_net' => 100, 'unit_price_gross' => 121];
    $printed = new PrintedLines(['lines' => [$line], 'recap' => [['vat_mode' => 'standard', ...$line]]], 'CZK', true);

    expect($printed->lines([(object) ['name' => 'Práce', 'quantity' => '1.000', 'unit' => 'hour', 'unit_price' => 100, 'vat_mode' => 'standard']])[0]['vat_rate'])->toBe(Typeset::number($rate))
        ->and($printed->recap()[0]['vat_rate'])->toBe(Typeset::number($rate));
})->with([[2100, '21 %'], [1250, '12,5 %'], [1205, '12,05 %']]);

it('snímek dodavatele bez údaje o plátci DPH tisk odmítne, netiskne potichu neplátce', function () {
    [$company, $document] = printedGoldenDocument('payer-net-split', true, true);
    $snapshot = $document->supplier_snapshot;
    unset($snapshot['vat_payer']);
    $document->supplier_snapshot = $snapshot;

    expect(fn () => printed($company, $document))->toThrow(LogicException::class, 'Snímek dodavatele nemá údaj o plátci DPH.');
});

it('adresa strany: obec bez ulic s číslem domu, zahraniční stát a PSČ beze změny, chybějící údaje null', function (array $address, array $expected) {
    $party = PrintedParty::of(['name' => 'Jan Novák', 'ico' => '', 'dic' => null, 'address' => $address]);

    expect([$party['street'], $party['city'], $party['country'], $party['ico'], $party['dic']])->toBe($expected);
})->with([
    'obec bez ulic' => [['street' => null, 'building_number' => '12', 'city' => 'Lhota', 'postal_code' => '39601', 'country' => 'CZ'], ['Lhota 12', '396'.Typeset::SPACE.'01 Lhota', null, null, null]],
    'Slovensko' => [['street' => 'Hlavná', 'building_number' => '5', 'city' => 'Bratislava', 'postal_code' => '81101', 'country' => 'SK'], ['Hlavná 5', '81101 Bratislava', 'Slovensko', null, null]],
    'bez adresy' => [[], ['', '', null, null, null]],
]);

/*
 * Údaj o zápisu v rejstříku u dodavatele (#1454): hotová věta z údajů firmy jde při vystavení do snímku a tisk ji
 * bere jen odtud. Chybí-li, doklad se vystaví a vytiskne bez ní.
 *
 * | Situace | Na dokladu u dodavatele |
 * |---|---|
 * | OSVČ se zápisem v živnostenském rejstříku | věta o zápisu |
 * | firma se spisovou značkou | spisová značka |
 * | údaj chybí (i jen mezery) | nic, doklad se vystaví |
 * | firma údaj po vystavení změní nebo smaže | tisk beze změny, údaj ze snímku |
 * | starý snímek bez údaje | nic |
 */

/** Vystavený doklad neplátce firmy s údajem o zápisu v rejstříku `$entry`. */
function printedWithRegistryEntry(?string $entry): array
{
    $company = GoldenDocuments::company(false);
    CompanyActions::run($company, new RunStatement('update companies set registry_entry = ? where id = ?', [$entry, $company->id]));

    return [$company, GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['non-payer']['input'])];
}

it('údaj o zápisu v rejstříku jde při vystavení do snímku dodavatele a na doklad', function (?string $entry, ?string $printedEntry) {
    [$company, $document] = printedWithRegistryEntry($entry);

    expect($document->supplier_snapshot)->toHaveKey('registry_entry', $entry)
        ->and(printed($company, $document)['supplier']['registry'])->toBe($printedEntry);
})->with([
    'OSVČ v živnostenském rejstříku' => ['Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6', 'Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6'],
    'firma se spisovou značkou' => ['Zapsáno v obchodním rejstříku, sp. zn. C 123456/MSPH', 'Zapsáno v obchodním rejstříku, sp. zn. C 123456/MSPH'],
    'údaj chybí' => [null, null],
    'jen mezery' => ["  \u{00A0}", null],
]);

it('pozdější změna nebo smazání údaje o zápisu u firmy tisk vystaveného dokladu nezmění', function (?string $later) {
    [$company, $document] = printedWithRegistryEntry('Zapsáno v obchodním rejstříku, sp. zn. C 123456/MSPH');
    $before = printed($company, $document);

    CompanyActions::run($company, new RunStatement('update companies set registry_entry = ? where id = ?', [$later, $company->id]));
    $after = printed($company, DocumentDrafts::load($company, $document->id));

    expect($after)->toBe($before)
        ->and($after['supplier']['registry'])->toBe('Zapsáno v obchodním rejstříku, sp. zn. C 123456/MSPH');
})->with(['jiný údaj' => 'Zapsáno v obchodním rejstříku, sp. zn. B 1/KSBR', 'smazaný údaj' => null]);

it('starý snímek dodavatele bez údaje o zápisu se tiskne bez něj', function () {
    [$company, $document] = printedWithRegistryEntry('Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6');
    $snapshot = $document->supplier_snapshot;
    unset($snapshot['registry_entry']);
    $document->supplier_snapshot = $snapshot;

    expect(printed($company, $document)['supplier']['registry'])->toBeNull();
});
