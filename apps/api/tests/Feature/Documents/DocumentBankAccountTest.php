<?php

use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;

/*
 * Bankovní účet dokladu (#271, rozhodnutí zakladatele 22. 11. 2026): výchozí účet firmy, nebo jiný zvolený
 * u dokladu. Zvolený účet je v otisku náhledu a zapečetí se ve snímku dodavatele; bezhotovostní doklad bez účtu
 * nevznikne.
 */

const ACCOUNT_SNAPSHOT = ['number' => '19-2000145399/0800', 'iban' => Issuing::ACCOUNT_IBAN];
const OTHER_ACCOUNT_SNAPSHOT = ['number' => '123/0600', 'iban' => Issuing::OTHER_IBAN];

/** Vystaví koncept `$id` bezhotovostně z náhledu s účtem `$seenAccountId`, vstup nese účet `$inputAccountId`. */
function issueCashless(Company $company, string $id, ?string $seenAccountId, ?string $inputAccountId): Result
{
    $dictation = Issuing::dictation($company, ['r1' => Issuing::freeRow()]);
    $seen = Issuing::terms($company, PaymentMethod::Cashless, bankAccountId: $seenAccountId);
    $action = Issuing::action($company, $id, $dictation, payment: $seen, bankAccountId: $inputAccountId);

    return Issuing::run($company, $action);
}

/** Přepne výchozí účet firmy příkazem SQL, mimo akci s podpisem. */
function switchDefaultAccount(Company $company, string $accountId): void
{
    CompanyActions::run($company, new RunStatement('update company_bank_accounts set is_default = false'));
    CompanyActions::run($company, new RunStatement('update company_bank_accounts set is_default = true where id = ?', [$accountId]));
}

it('bezhotovostní doklad dostane výchozí účet firmy, hotovostní ho dostane, pokud ho firma má', function (PaymentMethod $method, bool $withAccount, ?array $snapshot) {
    $company = Companies::create('Hájek');
    if ($withAccount) {
        Issuing::bankAccount($company);
    }
    $id = DocumentDrafts::create($company);

    $result = Issuing::run($company, Issuing::action($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()]), payment: Issuing::terms($company, $method)));
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and([$document->payment_method, $document->supplier_snapshot['bank_account']])->toEqual([$method->value, $snapshot])
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
})->with([
    'bezhotovostně s výchozím účtem' => [PaymentMethod::Cashless, true, ACCOUNT_SNAPSHOT],
    'v hotovosti s výchozím účtem' => [PaymentMethod::Cash, true, ACCOUNT_SNAPSHOT],
    'v hotovosti bez účtu' => [PaymentMethod::Cash, false, null],
]);

it('zvolený účet u dokladu má přednost před výchozím a zapečetí se', function () {
    $company = Companies::create('Hájek');
    Issuing::bankAccount($company);
    $other = Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false);
    $id = DocumentDrafts::create($company);

    $result = issueCashless($company, $id, $other, $other);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($company, $id)->supplier_snapshot['bank_account'])->toEqual(OTHER_ACCOUNT_SNAPSHOT)
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('jiný účet než v náhledu neprojde a číslo nespotřebuje', function (Closure $arrange) {
    $company = Companies::create('Hájek');
    $default = Issuing::bankAccount($company);
    $other = Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false);
    $id = DocumentDrafts::create($company);

    $result = $arrange($company, $id, $default, $other);

    expect($result->rejectionCode('none'))->toBe('preview_changed')
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
})->with([
    'výchozí účet se změnil mezi náhledem a vystavením' => [function (Company $company, string $id, string $default, string $other) {
        $dictation = Issuing::dictation($company, ['r1' => Issuing::freeRow()]);
        $action = Issuing::action($company, $id, $dictation, payment: Issuing::terms($company, PaymentMethod::Cashless));
        switchDefaultAccount($company, $other);

        return Issuing::run($company, $action);
    }],
    'náhled s výchozím účtem, vstup s jiným' => [fn (Company $company, string $id, string $default, string $other) => issueCashless($company, $id, null, $other)],
    'náhled s jiným účtem, vstup bez účtu' => [fn (Company $company, string $id, string $default, string $other) => issueCashless($company, $id, $other, null)],
]);

it('účet cizí firmy ani ID, které není UUID, doklad nedostane: 404 a nic se nezapečetí', function (Closure $account) {
    $company = Companies::create('Hájek');
    Issuing::bankAccount($company);
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::freeRow()]);

    expect(fn () => Issuing::run($company, new IssueDocument($id, 1, $dictation, [], 280000, str_repeat('0', 64), PaymentMethod::Cashless, bankAccountId: $account())))
        ->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT);
})->with([
    'účet cizí firmy' => [fn () => Issuing::bankAccount(Companies::create('Novák'))],
    'ne UUID' => [fn () => 'neni-uuid'],
    'neexistující účet' => [fn () => (string) Str::uuid7()],
]);

it('bezhotovostní doklad bez účtu firmy se odmítne dřív, než se vezme číslo; hotovostní projde', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::freeRow()]);
    $digest = Issuing::action($company, $id, $dictation)->previewDigest;

    $result = Issuing::run($company, new IssueDocument($id, 1, $dictation, [], 280000, $digest, PaymentMethod::Cashless));

    expect($result->rejectionCode('none'))->toBe('bank_account_required')
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0)
        ->and(Issuing::run($company, new IssueDocument($id, 1, $dictation, [], 280000, $digest, PaymentMethod::Cash))->ok())->toBeTrue();
});
