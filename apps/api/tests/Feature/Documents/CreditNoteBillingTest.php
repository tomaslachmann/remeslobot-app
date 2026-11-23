<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Dobropis ve stavu úhrady (#54, A2b): zbývá zaplatit počítá `DocumentBilling` z plateb i dobropisů. Faktura
 * z tabulky testů #54 má 15 130 Kč (1 513 000 haléřů), vystavená 5. 11. 2026 se splatností 19. 11. 2026.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10T12:00:00Z'));
});

/** @return array{Company, User, string} firma, její vlastník a vystavená faktura */
function creditBillingInvoice(): array
{
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);

    return [$company, $owner, CreditNotes::invoice($company)];
}

function creditBillingPay(Company $company, User $owner, string $documentId, ?int $amount = null): Result
{
    return CompanyActions::run($company, new RecordManualPayment($documentId, $amount), actor: Actor::tradesman($company->id, $owner->id));
}

/** @return array{int, BillingState} zbývá zaplatit a stav úhrady dokladu dnes */
function creditBillingOf(Company $company, string $documentId): array
{
    return CompanyContext::run($company->id, function () use ($company, $documentId) {
        $document = DocumentDrafts::load($company, $documentId);

        return [DocumentBilling::outstanding($document), DocumentBilling::state($document, $company->today())];
    });
}

it('zaplaceno 5 000 Kč, pak dobropis −650 Kč: zbývá 9 480 Kč, k úhradě, a víc zaplatit nejde', function () {
    [$company, $owner, $invoice] = creditBillingInvoice();
    creditBillingPay($company, $owner, $invoice, 500000);

    $credit = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000);

    expect($credit->data['invoice_outstanding'] ?? null)->toBe(948000)
        ->and(creditBillingOf($company, $invoice))->toBe([948000, BillingState::Payable])
        ->and(creditBillingPay($company, $owner, $invoice, 948001)->rejectionCode(''))->toBe('allocation_exceeds_document')
        ->and(creditBillingPay($company, $owner, $invoice)->data)->toMatchArray(['outstanding' => 0, 'billing_state' => 'paid']);
});

it('plně dobropisovaná faktura není k úhradě ani po splatnosti a platbu k ní nejde zapsat', function () {
    [$company, $owner, $invoice] = creditBillingInvoice();
    $job = DocumentDrafts::load($company, $invoice)->job_id;

    $credit = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000);
    $this->travelTo(CarbonImmutable::parse('2026-11-25T12:00:00Z'));

    expect($credit->data['invoice_outstanding'] ?? null)->toBe(0)
        ->and(creditBillingOf($company, $invoice))->toBe([0, BillingState::Paid])
        ->and(CompanyContext::run($company->id, fn () => [DocumentBilling::ofJob($job, $company->today()), DocumentBilling::hasOpen($job, $company->today())]))
        ->toBe([BillingState::Paid, false])
        ->and(creditBillingPay($company, $owner, $invoice)->rejectionCode(''))->toBe('nothing_to_pay');
});

it('částečně dobropisovaná faktura po splatnosti je dál po splatnosti se zbytkem', function () {
    [$company, , $invoice] = creditBillingInvoice();
    CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    $this->travelTo(CarbonImmutable::parse('2026-11-20T12:00:00Z'));

    expect(creditBillingOf($company, $invoice))->toBe([1448000, BillingState::Overdue]);
});

it('dobropis sám úhradu nemá: stav nic, zbývá 0 a platbu k němu nejde zapsat; koncept dobropisu fakturu nesníží', function () {
    [$company, $owner, $invoice] = creditBillingInvoice();
    $credit = CreditNotes::draft($company, $invoice);
    expect(creditBillingOf($company, $invoice))->toBe([1513000, BillingState::Payable])
        ->and(creditBillingOf($company, $credit))->toBe([0, BillingState::None]);

    CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON));

    expect(creditBillingOf($company, $credit))->toBe([0, BillingState::None])
        ->and(creditBillingPay($company, $owner, $credit)->rejectionCode(''))->toBe('nothing_to_pay')
        ->and(creditBillingOf($company, $invoice))->toBe([1448000, BillingState::Payable]);
});

it('zaplaceno celé, pak dobropis −650 Kč: přeplatek 650 Kč, stav uhrazeno', function () {
    [$company, $owner, $invoice] = creditBillingInvoice();
    creditBillingPay($company, $owner, $invoice);

    $credit = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000);

    expect($credit->data['invoice_outstanding'] ?? null)->toBe(-65000)
        ->and(creditBillingOf($company, $invoice))->toBe([-65000, BillingState::Paid])
        ->and(creditBillingPay($company, $owner, $invoice)->rejectionCode(''))->toBe('nothing_to_pay');
});

it('stavy sady dokladů jedním dotazem: dobropis sníží jen svou fakturu', function () {
    [$company, , $credited] = creditBillingInvoice();
    $other = CreditNotes::invoice($company);
    CreditNotes::issue($company, $credited, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000);

    $states = CompanyContext::run($company->id, fn () => DocumentBilling::states([DocumentDrafts::load($company, $credited), DocumentDrafts::load($company, $other)], $company->today()));

    expect($states)->toBe([$credited => BillingState::Paid, $other => BillingState::Payable])
        ->and(creditBillingOf($company, $other))->toBe([1513000, BillingState::Payable]);
});

it('balances() u částečně dobropisované faktury dá týž zbytek a stav jako outstanding a states; dobropis sám nic', function () {
    [$company, $owner, $invoice] = creditBillingInvoice();
    creditBillingPay($company, $owner, $invoice, 500000);
    $credit = (string) CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->data['document_id'];

    $balances = CompanyContext::run($company->id, fn () => DocumentBilling::balances([DocumentDrafts::load($company, $invoice), DocumentDrafts::load($company, $credit)], $company->today()));

    expect($balances)->toBe([
        $invoice => ['state' => BillingState::Payable, 'outstanding' => 948000],
        $credit => ['state' => BillingState::None, 'outstanding' => 0],
    ])
        ->and(creditBillingOf($company, $invoice))->toBe([948000, BillingState::Payable]);
});
