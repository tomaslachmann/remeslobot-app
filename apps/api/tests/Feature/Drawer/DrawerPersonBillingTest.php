<?php

use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Čtení člověka z šuplíku nese zákaz kontaktu a fakturační údaje (#1565): detail je ukazuje řemeslníkovi.
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

/** Čtení člověka `$person` přihlášeným řemeslníkem. */
function drawerPersonRead(mixed $test, string $person, ?string $token = null, ?string $company = null)
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company)."/drawer/records/people/{$person}");
}

it('člověk bez zákazu a bez údajů má contact_refused false a billing null', function () {
    $read = drawerPersonRead($this, People::create($this->firm, 'Jana Nováková', '+420777000902'))->assertOk();

    expect($read->json('contact_refused'))->toBeFalse()
        ->and($read->json('billing'))->toBeNull()
        ->and($read->json('roles'))->toBe(['customer']);
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/people/{person}');
});

it('s částí údajů nese zbytek jako null, adresa bez částí je null', function () {
    $person = People::create($this->firm, 'Jana Nováková', '+420777000902');
    CompanyActions::run($this->firm, new RunStatement("update persons set contact_refused = true, billing_name = 'Nováková Interiéry', ico = '27074358' where id = ?", [$person]));

    $read = drawerPersonRead($this, $person)->assertOk();

    expect($read->json('contact_refused'))->toBeTrue()
        ->and($read->json('billing'))->toBe(['name' => 'Nováková Interiéry', 'address' => null, 'ico' => '27074358', 'dic' => null]);
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/people/{person}');
});

it('úplná adresa nese všech pět částí', function () {
    $person = People::create($this->firm, 'Jana Nováková', '+420777000902');
    CompanyActions::run($this->firm, new RunStatement("update persons set billing_street = 'Dlouhá', billing_building_number = '12', billing_city = 'Praha', billing_postal_code = '11000', billing_country = 'CZ', dic = 'CZ27074358' where id = ?", [$person]));

    $billing = drawerPersonRead($this, $person)->assertOk()->json('billing');

    expect($billing)->toBe([
        'name' => null,
        'address' => ['street' => 'Dlouhá', 'building_number' => '12', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ'],
        'ico' => null,
        'dic' => 'CZ27074358',
    ]);
});

it('přes ID sloučeného člověka přijde zákaz a údaje výsledného', function () {
    $into = People::create($this->firm, 'Jana Nováková', '+420777000902');
    $from = People::create($this->firm, 'Jana Nováková', '+420777000903');
    CompanyActions::run($this->firm, new RunStatement("update persons set contact_refused = true, billing_name = 'Nováková Interiéry' where id = ?", [$into]));
    People::merge($this->firm, $from, $into);

    $read = drawerPersonRead($this, $from)->assertOk();

    expect($read->json('address'))->toBe("people/{$into}")
        ->and($read->json('contact_refused'))->toBeTrue()
        ->and($read->json('billing.name'))->toBe('Nováková Interiéry');
});

it('člověk jiné firmy je 404 i s fakturačními údaji', function () {
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);
    $theirs = People::create(Companies::find($foreign), 'Cizí Zákazník', '+420777000904');
    CompanyActions::run(Companies::find($foreign), new RunStatement("update persons set billing_name = 'Cizí s.r.o.' where id = ?", [$theirs]));

    drawerPersonRead($this, $theirs)->assertNotFound();
    drawerPersonRead($this, $theirs, null, $foreign)->assertNotFound();
    expect(drawerPersonRead($this, $theirs, $foreignToken, $foreign)->assertOk()->json('billing.name'))->toBe('Cizí s.r.o.');
});
