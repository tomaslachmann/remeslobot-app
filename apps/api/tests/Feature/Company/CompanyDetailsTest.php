<?php

use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Company;
use App\Domain\Company\Details\DetailsSource;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CheckConstraints;
use Tests\Support\CompanyActions;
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
            'established_on' => '2009-05-12', 'ceased_on' => null, 'registry_entry' => null,
        ]);
    ApiContract::matches($search, 'POST', '/companies/{company}/business-register/search');
    expect($this->register->queries())->toBe(['Jan Zkušební, podlahy']);

    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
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

    // Nová živnost: IČO, které ARES ještě nezná, přímo přes API nedostane (#1498); bez IČO údaje jdou.
    $version = CompanyDetailsApi::version($this, $this->token, $this->company);
    $told = ['name' => 'Jan Hájek', 'vat_payer' => false, 'registry_entry' => null, 'version' => $version];
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", $told + ['ico' => '27082440'], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'signature_required');
    $manual = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", $told, IdempotencyKey::header());
    $manual->assertOk()->assertJson(['name' => 'Jan Hájek', 'ico' => null, 'dic' => null, 'address' => null, 'source' => 'manual']);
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

    CompanyDetailsApi::identified($this->company, null, true);
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", [
        'name' => 'Jan Zkušební', 'dic' => 'CZ7801011234', 'vat_payer' => true, 'registry_entry' => null, 'version' => CompanyDetailsApi::version($this, $this->token, $this->company),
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
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan', 'ico' => '27082441', 'vat_payer' => false, 'registry_entry' => null, 'version' => 1], IdempotencyKey::header())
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

it('plátce DPH bez DIČ a neplatné DIČ nebo stát odmítne validace', function (array $input, string $field) {
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan', 'registry_entry' => null, 'version' => 1, ...$input], IdempotencyKey::header())
        ->assertStatus(422)->assertOnlyJsonValidationErrors($field);
})->with([
    'plátce bez DIČ' => [['vat_payer' => true], 'dic'],
    'DIČ jiného tvaru' => [['vat_payer' => false, 'dic' => '7801011234'], 'dic'],
    'stát malými písmeny' => [['vat_payer' => false, 'address' => ['country' => 'cz']], 'address.country'],
    'neznámá část adresy' => [['vat_payer' => false, 'address' => ['floor' => '2']], 'address'],
]);

it('zastaralá verze je konflikt 409 a nic nezmění', function () {
    $this->register->add(Businesses::prague());
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
    $version = CompanyDetailsApi::version($this, $this->token, $this->company);
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => $version], IdempotencyKey::header())->assertOk();

    Log::spy();
    $conflict = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jiné jméno', 'vat_payer' => false, 'registry_entry' => null, 'version' => $version], IdempotencyKey::header());

    // Text pro člověka bez názvu třídy a ID agregátu; ty jsou jen v kontextu logu (#355).
    $conflict->assertStatus(409)->assertExactJson(['code' => 'conflict', 'message' => 'Údaje se mezitím změnily. Načti je znovu a zkus to ještě jednou.']);
    expect($conflict->getContent())->not->toContain('App\\')->not->toContain($this->company);
    Log::shouldHaveReceived('info')->with('Konflikt verze agregátu.', ['aggregate' => Company::class, 'key' => $this->company, 'expected_version' => $version])->once();
    ApiContract::matches($conflict, 'PUT', '/companies/{company}/details');
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/details")->assertJsonPath('name', 'Jan Zkušební')->assertJsonPath('version', $version + 1);
});

/*
 * Zakladatel 23. 12. 2026 k přímé změně IČO a plátcovství DPH přes API: „API ji odmítne“.
 */
it('přímá změna IČO nebo plátcovství DPH přes API neprojde a nic nezapíše', function (string $path, array $body) {
    $this->register->add(Businesses::prague(), Businesses::lhota());
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, false);
    $before = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/details")->json();

    $rejected = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/{$path}", $body + ['version' => $before['version']], IdempotencyKey::header());

    $rejected->assertStatus(422)->assertJsonPath('code', 'signature_required');
    ApiContract::matches($rejected, 'PUT', "/companies/{company}/{$path}");
    expect($this->withToken($this->token)->getJson("/api/companies/{$this->company}/details")->json())->toBe($before)
        ->and(CompanyDetailsApi::events($this->company))->toBe([]);
})->with([
    'ručně jiné IČO' => ['details', ['name' => 'Jan', 'ico' => '27074358', 'vat_payer' => false, 'registry_entry' => null]],
    'ručně bez IČO' => ['details', ['name' => 'Jan', 'vat_payer' => false, 'registry_entry' => null]],
    'ručně plátce DPH' => ['details', ['name' => 'Jan', 'ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => true, 'registry_entry' => null]],
    'z registru jiné IČO' => ['details/from-register', ['ico' => Businesses::LHOTA]],
    'z registru jiné plátcovství' => ['details/from-register', ['ico' => Businesses::PRAGUE]],
]);

it('ruční údaje se stejným IČO ponechají právní formu a činnosti z registru', function () {
    $this->register->add(Businesses::prague());
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
    $register = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => 1], IdempotencyKey::header())->assertOk();

    $manual = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan Zkušební', 'ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => true, 'registry_entry' => null, 'version' => 2], IdempotencyKey::header());

    $manual->assertOk()->assertJson(['name' => 'Jan Zkušební', 'source' => 'manual', 'address' => null]);
    expect($register->json('legal_form'))->not->toBeNull();
    foreach (['legal_form', 'legal_form_name', 'economic_activities'] as $field) {
        expect($manual->json($field))->toBe($register->json($field));
    }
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

/*
 * Údaj o zápisu v rejstříku (#1473). Věty z registru jsou pevné šablony (TODO(#487) u znění).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | OSVČ aktivní jen v živnostenském rejstříku, převzetí z ARES | věta o zápisu v živnostenském rejstříku, původ `register` |
 * | firma se spisovou značkou v ARES | věta se spisovou značkou, původ `register` |
 * | ARES údaj nedá | údaj prázdný (složka firmy říká, že chybí; doptání je #1474) |
 * | řemeslník napíše vlastní text | uloží se, jak ho napsal (konce řádků jako mezery, bez okrajových mezer), původ `manual` |
 * | po vlastním textu převzetí z ARES | vlastní text zůstane |
 * | ruční údaje bez textu | údaj smažou, další převzetí z ARES ho vyplní |
 * | text delší než 200 znaků | odmítne validace |
 */

const REGISTERED_FIRM = '27074358';

/** Subjekt `$business` registru se zápisem v rejstříku: spisovou značkou, nebo jen v živnostenském rejstříku. */
function withRegistryEntry(RegisteredBusiness $business, ?string $fileNumber, bool $tradeOnly, ?string $ico = null): RegisteredBusiness
{
    return new RegisteredBusiness(
        $ico === null ? $business->ico : Ico::parse($ico), $business->name, $business->dic, $business->vatPayer, $business->address, $business->legalForm,
        $business->establishedOn, $business->ceasedOn, $business->legalFormName, $business->economicActivities, $fileNumber, $tradeOnly,
    );
}

it('převzetí z registru uloží větu o zápisu v rejstříku, kterou karta ukázala', function (string $ico, ?string $entry) {
    CompanyDetailsApi::identified($this->company, $ico, $ico !== Businesses::LHOTA);
    $this->register->add(withRegistryEntry(Businesses::prague(), null, true), withRegistryEntry(Businesses::prague(), 'C 123456/MSPH', false, REGISTERED_FIRM), Businesses::lhota());
    CompanyDetailsApi::search($this, $this->token, $this->company, ['ico' => $ico])->assertOk()->assertJsonPath('matches.0.registry_entry', $entry);

    $confirmed = $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => $ico, 'version' => 1], IdempotencyKey::header());

    $confirmed->assertOk()->assertJsonPath('registry_entry', $entry)->assertJsonPath('registry_entry_source', $entry === null ? null : 'register');
    ApiContract::matches($confirmed, 'PUT', '/companies/{company}/details/from-register');
})->with([
    'OSVČ v živnostenském rejstříku' => [Businesses::PRAGUE, 'Fyzická osoba zapsaná v živnostenském rejstříku.'],
    'firma se spisovou značkou' => [REGISTERED_FIRM, 'Zapsáno v obchodním rejstříku, spisová značka C 123456/MSPH.'],
    'registr údaj nedá' => [Businesses::LHOTA, null],
]);

it('vlastní text řemeslníka se uloží, jak ho napsal, a převzetí z registru ho nepřepíše', function () {
    $this->register->add(withRegistryEntry(Businesses::prague(), null, true));
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
    $told = fn (?string $entry, int $version) => $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", [
        'name' => 'Jan Zkušební', 'ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => true, 'registry_entry' => $entry, 'version' => $version,
    ], IdempotencyKey::header());
    $fromRegister = fn (int $version) => $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => $version], IdempotencyKey::header());
    $written = 'Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6';

    $manual = $told("  Fyzická osoba zapsaná v živnostenském rejstříku,\r\nÚMČ Praha 6 \u{00A0}", 1);
    $manual->assertOk()->assertJsonPath('registry_entry', $written)->assertJsonPath('registry_entry_source', 'manual');
    ApiContract::matches($manual, 'PUT', '/companies/{company}/details');
    $fromRegister(2)->assertOk()->assertJsonPath('source', 'register')->assertJsonPath('registry_entry', $written)->assertJsonPath('registry_entry_source', 'manual');

    // Ruční údaje bez textu ho smažou a další převzetí z registru dá větu z registru.
    $told('   ', 3)->assertOk()->assertJsonPath('registry_entry', null)->assertJsonPath('registry_entry_source', null);
    $fromRegister(4)->assertOk()->assertJsonPath('registry_entry', 'Fyzická osoba zapsaná v živnostenském rejstříku.')->assertJsonPath('registry_entry_source', 'register');
});

it('věta z registru se při dalším převzetí z registru přepíše novou a ruční údaje bez textu ji smažou', function () {
    $fromRegister = fn (int $version) => $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details/from-register", ['ico' => Businesses::PRAGUE, 'version' => $version], IdempotencyKey::header());
    $this->register->add(withRegistryEntry(Businesses::prague(), null, true));
    CompanyDetailsApi::identified($this->company, Businesses::PRAGUE, true);
    $fromRegister(1)->assertOk()->assertJsonPath('registry_entry', 'Fyzická osoba zapsaná v živnostenském rejstříku.');

    // Registr má mezitím jiný stav (zápis ve veřejném rejstříku): původ `register` se nechrání.
    $this->register->add(withRegistryEntry(Businesses::prague(), 'C 123456/MSPH', false));
    $fromRegister(2)->assertOk()->assertJsonPath('registry_entry', 'Zapsáno v obchodním rejstříku, spisová značka C 123456/MSPH.')->assertJsonPath('registry_entry_source', 'register');

    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan Zkušební', 'ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => true, 'registry_entry' => null, 'version' => 3], IdempotencyKey::header())
        ->assertOk()->assertJsonPath('registry_entry', null)->assertJsonPath('registry_entry_source', null);
});

it('text údaje o zápisu delší než 200 znaků i vynechaný údaj odmítne validace', function () {
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", [
        'name' => 'Jan Zkušební', 'vat_payer' => false, 'registry_entry' => str_repeat('a', 201), 'version' => 1,
    ], IdempotencyKey::header())->assertStatus(422)->assertJsonValidationErrors('registry_entry');
    // Údaje se nahrazují celé: vynechaný údaj by ho potichu smazal, proto musí přijít, i jako null (review #1489 L1).
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/details", ['name' => 'Jan Zkušební', 'vat_payer' => false, 'version' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonValidationErrors('registry_entry');

    $company = CompanyContext::run($this->company, fn () => Company::current());
    expect(fn () => CompanyActions::run($company, new RunStatement('update companies set registry_entry = ? where id = ?', [str_repeat('a', 201), $company->id])))
        ->toThrow(QueryException::class, 'companies_registry_entry_length_check');
});

it('původ údaje o zápisu v kódu a CHECK v databázi mají stejné hodnoty', function () {
    expect(CheckConstraints::values('companies_registry_entry_source_check'))->toEqualCanonicalizing(array_column(DetailsSource::cases(), 'value'));
});
