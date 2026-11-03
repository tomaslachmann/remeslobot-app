<?php

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Firmy;

/*
 * Kdo smí údaje firmy číst a měnit: cizí firma je 404, člen jen čte a hledá, mění vlastník.
 */

it('firma A s ID firmy B dostane 404 a údaje B se nezmění', function () {
    ['token' => $token] = CompanyDetailsApi::owner($this);
    [$foreign] = Firmy::dve();
    Businesses::fake()->add(Businesses::praha());

    $this->withToken($token)->getJson("/api/companies/{$foreign->id}/details")->assertNotFound();
    $this->withToken($token)->getJson("/api/companies/{$foreign->id}/business-register?name=Jan")->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$foreign->id}/details/from-register", ['ico' => Businesses::PRAHA, 'version' => 1])->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$foreign->id}/details", ['name' => 'Cizí', 'vat_payer' => false, 'version' => 1])->assertNotFound();

    $after = CompanyContext::run($foreign->id, fn () => Company::query()->findOrFail($foreign->id));
    expect([$after->name, $after->ico, $after->details_source, $after->version])->toBe(['Hájek podlahy', null, null, $foreign->version]);
});

it('člen firmy údaje čte a hledá v registru, potvrdit je smí jen vlastník', function () {
    ['company' => $company] = CompanyDetailsApi::owner($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Firmy::clen(CompanyContext::run($company, fn () => Company::query()->findOrFail($company)), $member, 'member');
    Businesses::fake()->add(Businesses::praha());

    $this->withToken($memberToken)->getJson("/api/companies/{$company}/details")->assertOk();
    $this->withToken($memberToken)->getJson("/api/companies/{$company}/business-register?ico=".Businesses::PRAHA)->assertOk()->assertJsonPath('status', 'found');
    $this->withToken($memberToken)->putJson("/api/companies/{$company}/details/from-register", ['ico' => Businesses::PRAHA, 'version' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'owner_required');
    $this->withToken($memberToken)->putJson("/api/companies/{$company}/details", ['name' => 'Člen', 'vat_payer' => false, 'version' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'owner_required');
    expect(CompanyDetailsApi::events($company))->toBe([]);
});
