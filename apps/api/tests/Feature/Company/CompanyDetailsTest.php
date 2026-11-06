<?php

use App\Domain\Company\Company;
use App\Domain\Company\Details\DetailsSource;
use Illuminate\Support\Facades\Log;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CheckConstraints;
use Tests\Support\Http\IdempotencyKey;

/*
 * Šev 1 (#74): hledání v registru a potvrzení údajů firmy přes API, registr je fake.
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->register = Businesses::fake();
});

it('víc výsledků z ARES: řemeslník vybere ťuknutím a údaje se uloží z registru', function () {
    $this->register->answer('Jan Zkušební, podlahy', Businesses::prague(), Businesses::lhota());

    $search = CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan Zkušební, podlahy']);
    $search->assertOk()->assertJsonPath('status', 'found')->assertJsonPath('total', 2)->assertJsonCount(2, 'matches')
        ->assertJsonPath('matches.0.legal_form_name', 'Fyzická osoba podnikající dle živnostenského zákona')
        ->assertJsonPath('matches.0.economic_activities', [['code' => '43330', 'name' => 'Obkládání stěn a pokládání podlahových krytin']])
        ->assertJsonPath('matches.1', [
            'ico' => Businesses::LHOTA, 'name' => 'Jan Zkušební', 'dic' => null, 'vat_payer' => false,
            'address' => ['street' => 'Lhota', 'building_number' => '56', 'city' => 'Lhota', 'postal_code' => '79852', 'country' => 'CZ'],
            'legal_form' => '101', 'legal_form_name' => 'Fyzická osoba podnikající dle živnostenského zákona', 'economic_activities' => null,
            'established_on' => '2009-05-12', 'ceased_on' => null,
        ]);
    ApiContract::matches($search, 'POST', '/companies/{company}/business-register/search');
    expect($this->register->queries())->toBe(['Jan Zkušební, podlahy']);

    $version = CompanyDetailsApi::version($this, $this->token, $this->company);
    $confirmed = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => '088 12 349', 'version' => $version], IdempotencyKey::header());

    $confirmed->assertOk()->assertJson([
        'name' => 'Jan Zkušební', 'ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => true,
        'address' => ['street' => 'Zkušební', 'building_number' => '1522/53a', 'city' => 'Praha 6', 'postal_code' => '16200', 'country' => 'CZ'],
        'source' => 'register', 'version' => $version + 1,
        'legal_form' => '101', 'legal_form_name' => 'Fyzická osoba podnikající dle živnostenského zákona',
        'economic_activities' => [['code' => '43330', 'name' => 'Obkládání stěn a pokládání podlahových krytin']],
    ]);
    $details = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/details")->assertOk()
        ->assertJsonPath('legal_form', '101')
        ->assertJsonPath('legal_form_name', 'Fyzická osoba podnikající dle živnostenského zákona')
        ->assertJsonPath('economic_activities.0.name', 'Obkládání stěn a pokládání podlahových krytin');
    ApiContract::matches($details, 'GET', '/companies/{company}/details');
    expect($confirmed->json('confirmed_at'))->toBeString();
    ApiContract::matches($confirmed, 'PUT', '/companies/{company}/details/from-register');
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}")->assertJsonPath('name', 'Jan Zkušební');
    expect(CompanyDetailsApi::events($this->company))->toBe([['type' => 'company.details_confirmed', 'payload' => ['source' => 'register', 'version' => $version + 1]]])
        ->and(CompanyDetailsApi::events($this->company))->toContainNoPersonalData(['Jan Zkušební', Businesses::PRAGUE, 'CZ7801011234', 'Zkušební', '16200']);
});

it('ARES nikoho nenašel: odpověď je not_found a seznámení pokračuje IČO, novou živností nebo ručně', function () {
    $search = CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Hájek']);
    $search->assertOk()->assertExactJson(['status' => 'not_found', 'total' => 0, 'matches' => []]);
    ApiContract::matches($search, 'POST', '/companies/{company}/business-register/search');

    // Zkusit IČO: registr ho nevede.
    CompanyDetailsApi::search($this, $this->token, $this->company, ['ico' => '27082440'])
        ->assertOk()->assertJsonPath('status', 'not_found');
    $rejected = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => '27082440', 'version' => 1], IdempotencyKey::header());
    $rejected->assertStatus(422)->assertExactJson(['code' => 'not_in_register', 'message' => 'Registr subjekt s tímto IČO nevede.']);
    ApiContract::matches($rejected, 'PUT', '/companies/{company}/details/from-register');

    // Nová živnost: IČO, které ARES ještě nezná, se jen ověří tvarem.
    $manual = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", [
        'name' => 'Jan Hájek', 'ico' => '27082440', 'vat_payer' => false, 'version' => CompanyDetailsApi::version($this, $this->token, $this->company),
    ], IdempotencyKey::header());
    $manual->assertOk()->assertJson(['name' => 'Jan Hájek', 'ico' => '27082440', 'dic' => null, 'address' => null, 'source' => 'manual']);
    ApiContract::matches($manual, 'PUT', '/companies/{company}/details');
});

it('výpadek ARES není 500: hledání vrátí unavailable, převzetí odmítne a ručně to jde dál', function () {
    $this->register->unavailable();

    $search = CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan']);
    $search->assertOk()->assertExactJson(['status' => 'unavailable', 'total' => null, 'matches' => []]);
    CompanyDetailsApi::search($this, $this->token, $this->company, ['ico' => Businesses::PRAGUE])
        ->assertOk()->assertJsonPath('status', 'unavailable');

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'register_unavailable');

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", [
        'name' => 'Jan Zkušební', 'dic' => 'CZ7801011234', 'vat_payer' => true, 'version' => CompanyDetailsApi::version($this, $this->token, $this->company),
        'address' => ['street' => 'Zkušební', 'building_number' => '3', 'city' => 'Praha 6', 'postal_code' => '16200', 'country' => 'CZ'],
    ], IdempotencyKey::header())->assertOk()->assertJsonPath('source', 'manual')->assertJsonPath('address.city', 'Praha 6');
});

it('příliš mnoho shod je too_many s neznámým počtem', function () {
    $this->register->tooMany('Novák');

    CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Novák'])
        ->assertOk()->assertExactJson(['status' => 'too_many', 'total' => null, 'matches' => []]);
});

it('hledání jménem vrátí nejvýš nastavený počet shod a celkový počet', function () {
    config(['business_register.search_limit' => 1]);
    $this->register->answer('Jan Zkušební', Businesses::prague(), Businesses::lhota());

    CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan Zkušební'])
        ->assertOk()->assertJsonPath('total', 2)->assertJsonCount(1, 'matches');
});

it('neplatné IČO je odmítnutí invalid_ico, ne chyba serveru', function () {
    $search = CompanyDetailsApi::search($this, $this->token, $this->company, ['ico' => '27082441']);
    $search->assertStatus(422)->assertJsonPath('code', 'invalid_ico');
    ApiContract::matches($search, 'POST', '/companies/{company}/business-register/search');

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => '1234', 'version' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'invalid_ico');
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan', 'ico' => '27082441', 'vat_payer' => false, 'version' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'invalid_ico');
    expect($this->register->queries())->toBe([]);
});

it('hledání chce právě jedno z IČO a jména', function (array $body) {
    $response = CompanyDetailsApi::search($this, $this->token, $this->company, $body);

    $response->assertStatus(422)->assertJsonStructure(['message', 'errors']);
    ApiContract::matches($response, 'POST', '/companies/{company}/business-register/search');
})->with([[[]], [['ico' => '27082440', 'name' => 'Alza']], [['name' => '']]]);

it('hledání IČO ani jméno z query stringu nebere', function () {
    Businesses::fake()->add(Businesses::prague());

    $this->withToken($this->token)->postJson("/api/companies/{$this->company}/business-register/search?ico=".Businesses::PRAGUE)
        ->assertStatus(422)->assertJsonValidationErrors(['ico', 'name']);
    $this->withToken($this->token)->postJson("/api/companies/{$this->company}/business-register/search?ico=27082441", ['name' => 'Jan'])
        ->assertOk()->assertJsonPath('status', 'not_found');
    expect($this->register->queries())->toBe(['Jan']);
});

it('plátce DPH bez DIČ a neplatné DIČ nebo stát odmítne validace', function (array $input) {
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan', 'version' => 1, ...$input], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonStructure(['errors']);
})->with([
    'plátce bez DIČ' => [['vat_payer' => true]],
    'DIČ jiného tvaru' => [['vat_payer' => false, 'dic' => '7801011234']],
    'stát malými písmeny' => [['vat_payer' => false, 'address' => ['country' => 'cz']]],
    'neznámá část adresy' => [['vat_payer' => false, 'address' => ['floor' => '2']]],
]);

it('zastaralá verze je konflikt 409 a nic nezmění', function () {
    $this->register->add(Businesses::prague());
    $version = CompanyDetailsApi::version($this, $this->token, $this->company);
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => $version], IdempotencyKey::header())->assertOk();

    Log::spy();
    $conflict = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jiné jméno', 'vat_payer' => false, 'version' => $version], IdempotencyKey::header());

    // Text pro člověka bez názvu třídy a ID agregátu; ty jsou jen v kontextu logu (#355).
    $conflict->assertStatus(409)->assertExactJson(['code' => 'conflict', 'message' => 'Údaje se mezitím změnily. Načti je znovu a zkus to ještě jednou.']);
    expect($conflict->getContent())->not->toContain('App\\')->not->toContain($this->company);
    Log::shouldHaveReceived('info')->with('Konflikt verze agregátu.', ['aggregate' => Company::class, 'key' => $this->company, 'expected_version' => $version])->once();
    ApiContract::matches($conflict, 'PUT', '/companies/{company}/details');
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/details")->assertJsonPath('name', 'Jan Zkušební')->assertJsonPath('version', $version + 1);
});

it('ruční údaje celé nahradí dřívější z registru', function () {
    $this->register->add(Businesses::prague());
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())->assertOk();

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan Zkušební', 'vat_payer' => false, 'version' => 2], IdempotencyKey::header())
        ->assertOk()->assertJson(['ico' => null, 'dic' => null, 'vat_payer' => false, 'address' => null, 'source' => 'manual', 'version' => 3, 'legal_form' => null, 'legal_form_name' => null, 'economic_activities' => null]);
});

it('nepotvrzená firma má údaje bez zdroje a času potvrzení', function () {
    $response = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/details");

    $response->assertOk()->assertJson(['ico' => null, 'vat_payer' => false, 'address' => null, 'source' => null, 'confirmed_at' => null, 'legal_form' => null, 'legal_form_name' => null, 'economic_activities' => null]);
    ApiContract::matches($response, 'GET', '/companies/{company}/details');
});

it('dotazy do registru mají limit na uživatele', function () {
    foreach (range(1, 20) as $ignored) {
        CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan'])->assertOk();
    }

    $limited = CompanyDetailsApi::search($this, $this->token, $this->company, ['name' => 'Jan']);
    $limited->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');
    expect($limited->json('retry_after'))->toBeInt();
    ApiContract::matches($limited, 'POST', '/companies/{company}/business-register/search');
});

it('zdroj údajů v kódu a CHECK v databázi mají stejné hodnoty', function () {
    expect(CheckConstraints::values('companies_details_source_check'))->toEqualCanonicalizing(array_column(DetailsSource::cases(), 'value'));
});
