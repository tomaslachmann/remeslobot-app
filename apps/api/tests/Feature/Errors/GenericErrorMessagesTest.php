<?php

use App\Domain\Actions\AggregateLookup;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\Company\Company;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Kontrakt;

/*
 * Chyby, které vykreslí framework (#365): 404 z nenalezeného modelu, 500 a 401 mají obecný český
 * `message` bez názvů tříd a ID; tvar těla zůstává podle kontraktu (#354). Technický detail je
 * jen v logu.
 */

it('404 z nenalezeného modelu vrátí obecný český text bez třídy a ID, detail jde do logu', function () {
    $id = (string) Str::uuid7();
    Route::get('/api/test-errors/companies/{id}', fn (string $id) => AggregateLookup::find(Company::class, $id));
    Log::spy();

    $response = $this->getJson("/api/test-errors/companies/{$id}");

    $response->assertNotFound()->assertExactJson(['message' => 'Hledaná věc neexistuje, nebo k ní nemáš přístup.']);
    expect($response->getContent())->not->toContain('App\\')->not->toContain($id)->not->toContain('No query results');
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context) => $context['model'] === Company::class
        && $context['ids'] === [$id] && str_contains($context['detail'], $id));
});

it('404 cizí firmy z middleware má stejný obecný text a odpovídá kontraktu', function () {
    ['token' => $token] = CompanyDetailsApi::owner($this);
    ['company' => $foreign] = CompanyDetailsApi::owner($this);

    $response = $this->withToken($token)->getJson("/api/companies/{$foreign}")
        ->assertNotFound()->assertExactJson(['message' => 'Hledaná věc neexistuje, nebo k ní nemáš přístup.']);

    Kontrakt::odpovida($response, 'GET', '/companies/{company}');
});

it('500 vrátí obecný český text a výjimka se nahlásí s detailem', function () {
    Route::get('/api/test-errors/crash', fn () => throw new RuntimeException('Tajný detail App\\Domain\\Company\\Company 01a1'));
    Exceptions::fake();

    $response = $this->getJson('/api/test-errors/crash');

    $response->assertStatus(500)->assertExactJson(['message' => 'Něco se pokazilo na naší straně. Zkus to znovu.']);
    Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'Tajný detail App\\Domain\\Company\\Company 01a1');
});

it('401 bez platného tokenu vrátí obecný český text podle kontraktu', function (?string $token) {
    $request = $token === null ? $this : $this->withToken($token);

    $response = $request->getJson('/api/me')
        ->assertUnauthorized()->assertExactJson(['message' => 'Přihlášení neplatí. Přihlas se znovu.']);

    Kontrakt::odpovida($response, 'GET', '/me');
})->with([
    'bez tokenu' => [null],
    'neznámý token' => ['neplatny-token'],
]);

it('jiné stavy nesou dál vlastní text odmítnutí', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    CompanyDetailsApi::search($this, $token, $company, ['ico' => '12345678'])
        ->assertStatus(422)->assertExactJson(['code' => InvalidIco::CODE, 'message' => InvalidIco::create()->getMessage()]);
});
