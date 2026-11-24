<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Printing\PrintedDocument;
use App\Domain\Documents\Printing\PrintedLines;
use App\Domain\Documents\Printing\PrintedParty;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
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
        ->and($printed['dates']['taxable'])->toBe('5. 11. 2026');
})->with(['neplátce' => false, 'plátce' => true]);

it('hotovost: bez účtu a k úhradě zaokrouhleno na koruny jako samostatný řádek', function () {
    $company = GoldenDocuments::company(false);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['cash']['input'], account: null);
    $printed = printed($company, $document);

    expect($printed['payment'])->toMatchArray(['method' => 'hotově', 'account' => null, 'payable' => '15 130 Kč'])
        ->and($printed['sums']['cash_rounding'])->toBe('-0,40 Kč');
});

it('§ 92e nese větu o přenesení daňové povinnosti', function () {
    [$company, $document] = printedGoldenDocument('reverse-charge-92e', true, true);

    expect(printed($company, $document)['notices'])->toBe(['Daň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).']);
});

it('tisk a ISDOC téhož dokladu mají stejné číslo, VS a částky', function (string $fixture, bool $vatPayer) {
    [$company, $document] = printedGoldenDocument($fixture, $vatPayer, true);
    $printed = printed($company, $document);
    $isdoc = simplexml_load_string(CompanyContext::run($company->id, fn () => IsdocWriter::write($document)));
    $money = fn (SimpleXMLElement $amount): string => SpokenAmount::of((int) round((float) (string) $amount * 100));

    expect($printed['number'])->toBe((string) $isdoc->ID)
        ->and($printed['payment']['variable_symbol'])->toBe((string) $isdoc->PaymentMeans->Payment->Details->VariableSymbol)
        ->and($printed['sums']['total'])->toBe($money($isdoc->LegalMonetaryTotal->TaxInclusiveAmount))
        ->and($printed['sums']['base'])->toBe($money($isdoc->LegalMonetaryTotal->TaxExclusiveAmount))
        ->and($printed['payment']['payable'])->toBe($money($isdoc->LegalMonetaryTotal->PayableAmount));
})->with([
    'neplátce' => ['non-payer', false],
    'plátce' => ['payer-net-split', true],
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

it('sazba v procentech celými čísly: 21 %, 12,5 %, 12,05 %, 0 %', function (int $basisPoints, string $rate) {
    $line = ['amount' => 100, 'vat_rate_bp' => $basisPoints, 'base' => 100, 'vat' => 0, 'total' => 100, 'unit_price_net' => 100, 'unit_price_gross' => 100];
    $printed = new PrintedLines(['lines' => [$line], 'recap' => [$line]], 'CZK');

    expect($printed->lines([(object) ['name' => 'Práce', 'quantity' => '1.000', 'unit' => 'hour', 'unit_price' => 100]])[0]['vat_rate'])->toBe($rate)
        ->and($printed->recap(true)[0]['vat_rate'])->toBe($rate);
})->with([[2100, '21 %'], [1250, '12,5 %'], [1205, '12,05 %'], [0, '0 %']]);

it('adresa strany: obec bez ulic s číslem domu, zahraniční stát a PSČ beze změny, chybějící údaje null', function (array $address, array $expected) {
    $party = PrintedParty::of(['name' => 'Jan Novák', 'ico' => '', 'dic' => null, 'address' => $address]);

    expect([$party['street'], $party['city'], $party['country'], $party['ico'], $party['dic']])->toBe($expected);
})->with([
    'obec bez ulic' => [['street' => null, 'building_number' => '12', 'city' => 'Lhota', 'postal_code' => '39601', 'country' => 'CZ'], ['Lhota 12', '396 01 Lhota', null, null, null]],
    'Slovensko' => [['street' => 'Hlavná', 'building_number' => '5', 'city' => 'Bratislava', 'postal_code' => '81101', 'country' => 'SK'], ['Hlavná 5', '81101 Bratislava', 'Slovensko', null, null]],
    'bez adresy' => [[], ['', '', null, null, null]],
]);
