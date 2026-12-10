<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\Printing\PrintedDocument;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;

/*
 * QR platba vystaveného dokladu (#271, tabulka testů pro zakladatele): golden řetězce SPD 1.0 ze zapečetěného
 * snímku. Doklady jsou vystavené 5. 11. 2026 s výchozí lhůtou, splatnost je tedy 19. 11. 2026, a mají účet
 * 19-2000145399/0800. AC: QR nese stejnou částku k úhradě a VS jako doklad i jeho ISDOC.
 */

function documentQr(Company $company, Document $document): ?string
{
    return CompanyContext::run($company->id, fn () => DocumentQr::of($document));
}

/** Golden fixture součtů `$fixture` s jedinou položkou nahrazenou 1 ks za `$unitPrice` haléřů neplátce. */
function singleLineInput(int $unitPrice): array
{
    $input = GoldenTotals::all()['non-payer']['input'];
    $input['lines'] = [[...$input['lines'][0], 'quantity' => '1.000', 'unit_price' => $unitPrice]];

    return $input;
}

it('dá golden QR platbu bezhotovostní faktury se stejnou částkou a VS jako doklad a ISDOC', function (string $fixture, bool $vatPayer, string $qr) {
    $company = GoldenDocuments::company($vatPayer);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()[$fixture]['input']);
    $isdoc = simplexml_load_string(CompanyContext::run($company->id, fn () => IsdocWriter::write($document)));

    expect(documentQr($company, $document))->toBe($qr)
        ->and($qr)->toContain('*AM:'.$isdoc->LegalMonetaryTotal->PayableAmount.'*', '*X-VS:'.$isdoc->PaymentMeans->Payment->Details->VariableSymbol);
})->with([
    'plátce, 21 % a 12 %' => ['payer-net-split', true, 'SPD*1.0*ACC:CZ6508000000192000145399*AM:8423.45*CC:CZK*DT:20261119*MSG:2026000001*X-VS:2026000001'],
    'neplátce' => ['non-payer', false, 'SPD*1.0*ACC:CZ6508000000192000145399*AM:7000.00*CC:CZK*DT:20261119*MSG:2026000001*X-VS:2026000001'],
]);

// Doklad § 92e se bez DIČ odběratele nevystaví, proto odběratel s fakturačními údaji firmy.
it('dá golden QR platbu dokladu § 92e se stejnou částkou a VS jako jeho ISDOC', function () {
    $company = GoldenDocuments::company(true);
    $id = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $id);
    $document = GoldenDocuments::issue($company, $id, GoldenTotals::all()['reverse-charge-92e']['input']);
    $isdoc = simplexml_load_string(CompanyContext::run($company->id, fn () => IsdocWriter::write($document)));
    $qr = 'SPD*1.0*ACC:CZ6508000000192000145399*AM:7000.00*CC:CZK*DT:20261119*MSG:2026000001*X-VS:2026000001';

    expect(documentQr($company, $document))->toBe($qr)
        ->and($qr)->toContain('*AM:'.$isdoc->LegalMonetaryTotal->PayableAmount.'*', '*X-VS:'.$isdoc->PaymentMeans->Payment->Details->VariableSymbol);
});

it('hotovostní doklad QR platbu nedostane, ani když má účet', function (?array $account) {
    $company = GoldenDocuments::company(false);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['cash']['input'], account: $account);

    expect($document->payment_method)->toBe('cash')
        ->and(documentQr($company, $document))->toBeNull();
})->with([
    's účtem' => [GoldenDocuments::ACCOUNT],
    'bez účtu' => [null],
]);

it('dobropis QR platbu nedostane: částka k úhradě je záporná, peníze vrací dodavatel', function () {
    $company = GoldenDocuments::company(false);
    $invoice = DocumentDrafts::create($company);
    DocumentDrafts::issue($company, $invoice);
    $credit = DocumentDrafts::create($company, CreditNoteType::NAME, DocumentDrafts::load($company, $invoice)->job_id, $invoice);
    $document = GoldenDocuments::issue($company, $credit, GoldenTotals::all()['credit-note']['input']);

    expect([$document->payment_method, $document->totals['payable']])->toBe(['cashless', -65000])
        ->and(documentQr($company, $document))->toBeNull();
});

it('typ dokladu, který platební údaje nenese, nemá QR ani účet a VS v tisku, i když má kladnou částku na účet', function () {
    $company = GoldenDocuments::company(false);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['non-payer']['input']);
    $before = documentQr($company, $document);
    // Faktura, která platební údaje nenese: jediný rozdíl proti modulu faktury.
    $withoutDetails = new readonly class(new InvoiceType) implements DocumentType
    {
        public function __construct(private InvoiceType $invoice) {}

        public function name(): string
        {
            return $this->invoice->name();
        }

        public function corrects(): ?string
        {
            return $this->invoice->corrects();
        }

        public function allowsWithoutJob(): bool
        {
            return $this->invoice->allowsWithoutJob();
        }

        public function payableFits(int $total, int $payable, PaymentMethod $method): bool
        {
            return $this->invoice->payableFits($total, $payable, $method);
        }

        public function printedTitle(bool $vatPayer): string
        {
            return $this->invoice->printedTitle($vatPayer);
        }

        public function printedReference(): string
        {
            return $this->invoice->printedReference();
        }

        public function printedAmountLabel(): string
        {
            return $this->invoice->printedAmountLabel();
        }

        public function printsPaymentDetails(): bool
        {
            return false;
        }

        public function isdocCode(): int
        {
            return $this->invoice->isdocCode();
        }

        public function documentNumber(int $year, int $number): string
        {
            return $this->invoice->documentNumber($year, $number);
        }

        public function paymentReference(int $year, int $number): string
        {
            return $this->invoice->paymentReference($year, $number);
        }
    };
    app()->instance(DocumentTypes::class, new DocumentTypes([$withoutDetails, new CreditNoteType]));
    $printed = CompanyContext::run($company->id, fn () => PrintedDocument::of($document));

    expect([$document->payment_method, $document->totals['payable']])->toBe(['cashless', 700000])
        ->and($before)->not->toBeNull()
        ->and(documentQr($company, $document))->toBeNull()
        ->and([$printed['payment']['account'], $printed['payment']['variable_symbol']])->toBe([null, null]);
});

it('částku, kterou formát QR platby nenese, QR platba nedostane', function (int $unitPrice, ?string $amount) {
    $company = GoldenDocuments::company(false);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), singleLineInput($unitPrice));
    $qr = documentQr($company, $document);

    expect($qr === null ? null : explode('*', $qr)[3])->toBe($amount);
})->with([
    'nulová' => [0, null],
    'haléř' => [1, 'AM:0.01'],
    'nejvyšší, 9 999 999,99 Kč' => [999_999_999, 'AM:9999999.99'],
    'nad mez formátu' => [1_000_000_000, null],
]);

it('QR platba vzniká jen z vystaveného dokladu', function () {
    $company = GoldenDocuments::company(false);

    expect(fn () => documentQr($company, DocumentDrafts::load($company, DocumentDrafts::create($company))))->toThrow(LogicException::class);
});

it('účet ve snímku, jehož IBAN nepatří k číslu nebo číslo není platné, je chyba, ne QR na jiný účet', function (array $account) {
    $company = GoldenDocuments::company(false);
    $document = GoldenDocuments::issue($company, DocumentDrafts::create($company), GoldenTotals::all()['non-payer']['input'], account: $account);

    expect(fn () => documentQr($company, $document))->toThrow(LogicException::class);
})->with([
    'IBAN jiného účtu' => [['number' => '19-2000145399/0800', 'iban' => 'CZ9106000000000000000123']],
    'neplatné číslo' => [['number' => '19-2000145398/0800', 'iban' => 'CZ6508000000192000145399']],
]);
