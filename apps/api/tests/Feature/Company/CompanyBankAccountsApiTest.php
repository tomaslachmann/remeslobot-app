<?php

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Http\IdempotencyKey;

/*
 * Šev 1 (#1559): bankovní účty firmy ke čtení v údajích firmy (`GET /companies/{company}/details`) pro aplikaci.
 * Účty jsou jen ke čtení, zapisuje je Bára kartou s podpisem (#1557). Firma vidí jen své účty (izolace firem).
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
    $this->company = CompanyContext::run($this->companyId, fn () => Company::query()->findOrFail($this->companyId));
});

const DETAILS_DEFAULT_ACCOUNT = ['number' => '19-2000145399/0800', 'iban' => Issuing::ACCOUNT_IBAN, 'default' => true];

const DETAILS_SECOND_ACCOUNT = ['number' => '123/0600', 'iban' => Issuing::OTHER_IBAN, 'default' => false];

it('firma se dvěma účty: údaje firmy vrátí oba, výchozí první a označený', function () {
    Issuing::bankAccount($this->company, Issuing::OTHER_IBAN, false);
    Issuing::bankAccount($this->company);

    $details = $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/details");

    $details->assertOk()->assertJsonPath('bank_accounts', [DETAILS_DEFAULT_ACCOUNT, DETAILS_SECOND_ACCOUNT]);
    ApiContract::matches($details, 'GET', '/companies/{company}/details');
});

it('firma bez účtu má prázdný seznam a odebraný účet se neukáže', function () {
    $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/details")->assertOk()->assertJsonPath('bank_accounts', []);

    Issuing::bankAccount($this->company);
    $removed = Issuing::bankAccount($this->company, Issuing::OTHER_IBAN, false);
    CompanyActions::run($this->company, new RunStatement('update company_bank_accounts set removed_at = now() where id = ?', [$removed]));

    $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/details")->assertOk()->assertJsonPath('bank_accounts', [DETAILS_DEFAULT_ACCOUNT]);
});

it('cizí firma je 404 a její účty se neukážou', function () {
    [$foreign] = Companies::two();
    Issuing::bankAccount($foreign);

    $this->withToken($this->token)->getJson("/api/companies/{$foreign->id}/details")->assertNotFound()->assertDontSee(Issuing::ACCOUNT_IBAN);
    $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/details")->assertOk()->assertJsonPath('bank_accounts', []);
});

it('bez přihlášení je 401: zákazník se do aplikace nepřihlašuje a účty firmy z API nedostane', function () {
    Issuing::bankAccount($this->company);

    $this->flushHeaders()->getJson("/api/companies/{$this->companyId}/details")->assertUnauthorized()->assertDontSee(Issuing::ACCOUNT_IBAN);
});

it('ruční změna údajů vrátí v odpovědi i účty firmy', function () {
    Issuing::bankAccount($this->company);
    $version = CompanyDetailsApi::version($this, $this->token, $this->companyId);

    $updated = $this->withToken($this->token)
        ->putJson("/api/companies/{$this->companyId}/details", ['name' => 'Hájek podlahy', 'vat_payer' => false, 'registry_entry' => null, 'version' => $version], IdempotencyKey::header());

    $updated->assertOk()->assertJsonPath('bank_accounts', [DETAILS_DEFAULT_ACCOUNT]);
    ApiContract::matches($updated, 'PUT', '/companies/{company}/details');
});
