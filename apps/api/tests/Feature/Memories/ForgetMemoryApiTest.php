<?php

use App\Domain\Users\AccessTokens;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Users\SignIns;

/*
 * Šev 1 (#286, K5: zlepšování musí být vidět): co se Bára naučila, řemeslník ve výpisu paměti vidí
 * s datem a původem a může to vrátit. Vrácení je totéž zapomenutí jako „tohle zapomeň“ v rozhovoru
 * (`ForgetMemory`) a platí pro ně stejná hranice jako pro výpis.
 */

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

function forgetMemoryApi(mixed $test, string $memory, ?string $key = null, ?string $token = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
        ->postJson("/api/companies/{$test->company}/memories/{$memory}/forget");
}

/**
 * Výpis paměti přihlášeného řemeslníka (řádky záznamů druhu `memories`).
 *
 * @return list<array<string, mixed>>
 */
function learnedRows(mixed $test): array
{
    return $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records?kind=memories")->assertOk()->json('items');
}

it('u každé paměti je ve výpisu datum a původ; vrácení ji zapomene a z výpisu zmizí', function () {
    $customer = People::create($this->firm, 'Jana Horáková', '+420777000111');
    $kept = Memories::id(Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $customer));
    $this->travel(1)->days();
    $returned = Memories::id(Memories::remember($this->firm, 'Klíče jsou pod rohožkou.', 'person', $customer, origin: 'observed'));

    $rows = learnedRows($this);
    expect(array_column($rows, 'origin', 'address'))->toBe(["memories/{$returned}" => 'observed', "memories/{$kept}" => 'said'])
        ->and(array_column($rows, 'date'))->toBe(['2026-11-03T10:00:00+01:00', '2026-11-02T10:00:00+01:00']);

    $response = forgetMemoryApi($this, $returned)->assertNoContent();
    ApiContract::matches($response, 'POST', '/companies/{company}/memories/{memory}/forget');

    expect(array_column(learnedRows($this), 'address'))->toBe(["memories/{$kept}"])
        ->and(Memories::stored($this->firm, $returned))->toMatchArray(['text' => null]);
});

it('opakovaný požadavek se stejným klíčem nic znovu neprovede; jiný klíč zapomenutou paměť nenajde', function () {
    $memory = Memories::id(Memories::remember($this->firm, 'Lepidlo bereme u Nováka.', kind: 'preference'));
    $key = (string) Str::uuid7();

    forgetMemoryApi($this, $memory, $key)->assertNoContent();
    forgetMemoryApi($this, $memory, $key)->assertNoContent();

    expect(array_column(CompanyActions::events($this->firm, 'memory.forgotten'), 'aggregate_id'))->toBe([$memory]);
    forgetMemoryApi($this, $memory)->assertNotFound();
});

it('paměť o kolegovi ani paměť jiné firmy vrátit nejde (404) a zůstane', function () {
    $colleague = new User;
    $colleagueToken = SignIns::newUser($this);
    $colleague->id = (string) app(AccessTokens::class)->userId($colleagueToken);
    Companies::addMember($this->firm, $colleague, 'member');
    $habit = Memories::id(Memories::remember($this->firm, 'Pavel nebere hovory po páté.', 'tradesman', $colleague->id, 'preference'));
    $foreign = Companies::create('Novák instalace');
    $theirs = Memories::id(Memories::remember($foreign, 'Zvonit dvakrát.'));

    forgetMemoryApi($this, $habit)->assertNotFound();
    forgetMemoryApi($this, $theirs)->assertNotFound();
    forgetMemoryApi($this, (string) Str::uuid7())->assertNotFound();

    expect(Memories::stored($this->firm, $habit)['text'])->toBe('Pavel nebere hovory po páté.')
        ->and(Memories::stored($foreign, $theirs)['text'])->toBe('Zvonit dvakrát.');
    // Kolega svoji paměť vrátit může.
    forgetMemoryApi($this, $habit, token: $colleagueToken)->assertNoContent();
});

it('týž klíč u jiné paměti je jiný požadavek: odmítnutí a druhá paměť zůstane', function () {
    $first = Memories::id(Memories::remember($this->firm, 'Lepidlo bereme u Nováka.'));
    $second = Memories::id(Memories::remember($this->firm, 'Zvonit dvakrát.'));
    $key = (string) Str::uuid7();

    forgetMemoryApi($this, $first, $key)->assertNoContent();
    $reused = forgetMemoryApi($this, $second, $key)->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    ApiContract::matches($reused, 'POST', '/companies/{company}/memories/{memory}/forget');

    expect(Memories::stored($this->firm, $second)['text'])->toBe('Zvonit dvakrát.')
        ->and(array_column(CompanyActions::events($this->firm, 'memory.forgotten'), 'aggregate_id'))->toBe([$first]);
});
