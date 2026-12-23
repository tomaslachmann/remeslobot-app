<?php

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\LegalForm;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Http\IdempotencyKey;

/*
 * Pravidla převzetí z registru (#74, review kola 1): síť mimo transakci, zaniklý subjekt, dlouhé jméno.
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->register = Businesses::fake();
});

it('na ARES čeká hledání i převzetí mimo transakci a kontext firmy v databázi', function () {
    $this->register->answer('Jan Zkušební', Businesses::prague());
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
    $baseline = DB::transactionLevel();
    $seen = [];
    $this->register->onLookup(function () use (&$seen) {
        $seen[] = [DB::transactionLevel(), CompanyContext::current()];
    });

    CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan Zkušební'])->assertOk();
    CompanyDetailsApi::search($this, $this->token, $this->company, ['ico' => Businesses::PRAGUE])->assertOk();
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())
        ->assertOk()->assertJsonPath('source', 'register');

    // Transakce testu je jediná otevřená; firma je známá jen v PHP (`actingFor`).
    expect($seen)->toBe(array_fill(0, 3, [$baseline, strtolower($this->company)]));
});

it('zaniklý subjekt jde ve výsledcích vidět, převzít ho nejde a ručně to jde dál', function () {
    $ceased = new RegisteredBusiness(Ico::parse(Businesses::LHOTA), 'Jan Zkušební', null, false, null, LegalForm::parse('101'), '2009-05-12', '2020-12-31');
    $this->register->answer('Jan Zkušební', $ceased);

    CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan Zkušební'])
        ->assertOk()->assertJsonPath('matches.0.ceased_on', '2020-12-31');
    $rejected = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::LHOTA, 'version' => 1], IdempotencyKey::header());

    $rejected->assertStatus(422)->assertJsonPath('code', 'business_ceased');
    ApiContract::matches($rejected, 'PUT', '/companies/{company}/details/from-register');
    expect(CompanyDetailsApi::events($this->company))->toBe([]);
    CompanyDetailsApi::identified($this->company, Businesses::LHOTA, false);
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan Zkušební', 'ico' => Businesses::LHOTA, 'vat_payer' => false, 'registry_entry' => null, 'version' => 1], IdempotencyKey::header())
        ->assertOk()->assertJsonPath('source', 'manual');
});

it('dlouhé obchodní jméno a adresa z registru se uloží celé, ne chybou 500', function () {
    $name = str_repeat('Zkušební stavební společnost ', 15);
    $street = str_repeat('Dlouhá ', 50);
    $this->register->add(new RegisteredBusiness(
        Ico::parse(Businesses::PRAGUE), $name, null, false, new BusinessAddress($street, '1/2', 'Praha 6', '16200', 'CZ'), LegalForm::parse('121'), null, null,
    ));

    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, false);

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())
        ->assertOk()->assertJsonPath('name', $name)->assertJsonPath('address.street', $street);
    expect(strlen($name))->toBeGreaterThan(255);
});

it('plátce DPH bez DIČ z registru (skupina DPH bez DIČ skupiny) převzít nejde, ručně ano', function () {
    $this->register->add(new RegisteredBusiness(
        Ico::parse(Businesses::PRAGUE), 'Jan Zkušební', null, true, null, LegalForm::parse('101'), '2014-03-01', null,
    ));

    $rejected = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header());

    $rejected->assertStatus(422)->assertJsonPath('code', 'vat_id_required');
    ApiContract::matches($rejected, 'PUT', '/companies/{company}/details/from-register');
    expect(CompanyDetailsApi::events($this->company))->toBe([]);
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", [
        'name' => 'Jan Zkušební', 'ico' => Businesses::PRAGUE, 'dic' => 'CZ699000001', 'vat_payer' => true, 'registry_entry' => null, 'version' => 1,
    ], IdempotencyKey::header())->assertOk()->assertJsonPath('dic', 'CZ699000001');
});
