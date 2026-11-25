<?php

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Http\RespondingCheck;

/*
 * Kdo smí údaje firmy číst a měnit: cizí firma je 404, člen jen čte a hledá, mění vlastník.
 */

it('firma A s ID firmy B dostane 404 a údaje B se nezmění', function () {
    ['token' => $token] = CompanyDetailsApi::owner($this);
    [$foreign] = Companies::two();
    Businesses::fake()->add(Businesses::prague());

    $this->withToken($token)->getJson("/api/companies/{$foreign->id}/details")->assertNotFound();
    CompanyDetailsApi::search($this, $token, $foreign->id, ['name' => 'Jan'])->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$foreign->id}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$foreign->id}/details", ['name' => 'Cizí', 'vat_payer' => false, 'registry_entry' => null, 'version' => 1], IdempotencyKey::header())->assertNotFound();

    $after = CompanyContext::run($foreign->id, fn () => Company::query()->findOrFail($foreign->id));
    expect([$after->name, $after->ico, $after->details_source, $after->version])->toBe(['Hájek podlahy', null, null, $foreign->version]);
});

it('dotaz do registru bez platného tokenu je 401', function () {
    [$company] = Companies::two();

    CompanyDetailsApi::search($this, 'neplatny-token', $company->id, ['name' => 'Jan'])->assertUnauthorized();
    $this->withToken('neplatny-token')->putJson("/api/companies/{$company->id}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())
        ->assertUnauthorized();
});

it('odpověď, kterou ověřovací middleware vrátí místo výjimky, kontroler nepustí', function (string $alias) {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    app('router')->aliasMiddleware($alias, RespondingCheck::class);
    $lookups = 0;
    Businesses::fake()->onLookup(function () use (&$lookups) {
        $lookups++;
    });

    CompanyDetailsApi::search($this, $token, $company, ['name' => 'Jan'])->assertNotFound()->assertExactJson(['message' => 'Odmítnuto odpovědí.']);
    $this->withToken($token)->putJson("/api/companies/{$company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())->assertNotFound();
    expect($lookups)->toBe(0);
})->with(['user', 'company']);

it('člen firmy údaje čte a hledá v registru, potvrdit je smí jen vlastník', function () {
    ['company' => $company] = CompanyDetailsApi::owner($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember(CompanyContext::run($company, fn () => Company::query()->findOrFail($company)), $member, 'member');
    Businesses::fake()->add(Businesses::prague());

    $this->withToken($memberToken)->getJson("/api/companies/{$company}/details")->assertOk();
    CompanyDetailsApi::search($this, $memberToken, $company, ['ico' => Businesses::PRAGUE])->assertOk()->assertJsonPath('status', 'found');
    // Roli ověří dřív, než se zeptá registru: člen nespotřebuje dotaz a při výpadku dostane owner_required.
    Businesses::fake()->unavailable();
    $lookups = 0;
    Businesses::fake()->onLookup(function () use (&$lookups) {
        $lookups++;
    });
    $this->withToken($memberToken)->putJson("/api/companies/{$company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'owner_required');
    expect($lookups)->toBe(0);
    $this->withToken($memberToken)->putJson("/api/companies/{$company}/details", ['name' => 'Člen', 'vat_payer' => false, 'registry_entry' => null, 'version' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'owner_required');
    expect(CompanyDetailsApi::events($company))->toBe([]);
});
