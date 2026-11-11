<?php

use App\Domain\Actions\AggregateLookup;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\Company\Company;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;

/*
 * Chyby, které vykreslí framework (#365, #371, #920): 404 z nenalezeného modelu, 500, 400, 401, 405
 * a 503 z údržby mají obecný český `message` bez názvů tříd, ID a cest rout; tvar těla i hlavičky
 * zůstávají podle kontraktu (#354). Technický detail je jen v logu.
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

    ApiContract::matches($response, 'GET', '/companies/{company}');
});

it('500 vrátí obecný český text a výjimka se nahlásí s detailem', function () {
    Route::get('/api/test-errors/crash', fn () => throw new RuntimeException('Tajný detail App\\Domain\\Company\\Company 01a1'));
    Exceptions::fake();

    $response = $this->getJson('/api/test-errors/crash');

    $response->assertStatus(500)->assertExactJson(['message' => 'Něco se pokazilo na naší straně. Zkus to znovu.']);
    Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'Tajný detail App\\Domain\\Company\\Company 01a1');
});

it('v ladicím režimu zůstane trasa a skutečný text výjimky v exception_message', function () {
    config(['app.debug' => true]);
    Route::get('/api/test-errors/crash', fn () => throw new RuntimeException('Skutečný detail'));

    $body = $this->getJson('/api/test-errors/crash')->assertStatus(500)->json();

    expect($body['message'])->toBe('Něco se pokazilo na naší straně. Zkus to znovu.')
        ->and($body['exception_message'])->toBe('Skutečný detail')
        ->and($body['exception'])->toBe(RuntimeException::class)
        ->and($body)->toHaveKey('trace');
});

it('text z abort(404) se přepíše také: vlastní text 404 patří do odpovědi kontroleru', function () {
    Route::get('/api/test-errors/abort', fn () => abort(404, 'Pozvánka vypršela.'));

    $this->getJson('/api/test-errors/abort')
        ->assertNotFound()->assertExactJson(['message' => 'Hledaná věc neexistuje, nebo k ní nemáš přístup.']);
});

it('odpověď mimo JSON (HTML z prohlížeče) zůstane beze změny', function () {
    $response = $this->get('/test-errors/neexistujici-stranka', ['Accept' => 'text/html']);

    $response->assertNotFound();
    expect($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($response->getContent())->not->toContain('Hledaná věc neexistuje');
});

it('401 bez platného tokenu vrátí obecný český text podle kontraktu', function (?string $token) {
    $request = $token === null ? $this : $this->withToken($token);

    $response = $request->getJson('/api/me')
        ->assertUnauthorized()->assertExactJson(['message' => 'Přihlášení už neplatí. Přihlas se znovu.']);

    ApiContract::matches($response, 'GET', '/me');
})->with([
    'bez tokenu' => [null],
    'neznámý token' => ['neplatny-token'],
]);

it('405 vrátí obecný český text bez cesty routy a nechá hlavičku Allow', function () {
    $response = $this->postJson('/api/me');

    $response->assertStatus(405)->assertExactJson(['message' => 'Tuhle akci server nezná. Aktualizuj aplikaci a zkus to znovu.']);
    expect($response->getContent())->not->toContain('api/me')->not->toContain('not supported')
        ->and($response->headers->get('Allow'))->toBe('GET, HEAD');
});

it('400 z cesty s neplatným UTF-8 vrátí obecný český text místo anglického', function () {
    $response = $this->getJson('/api/companies/%FF');

    $response->assertStatus(400)->assertExactJson(['message' => 'Adresa požadavku je poškozená. Aktualizuj aplikaci a zkus to znovu.']);
    expect($response->getContent())->not->toContain('Malformed');
});

it('503 při údržbě (artisan down) vrátí obecný český text a nechá Retry-After', function () {
    // Údržba jen v paměti tohoto procesu: soubor `storage/framework/down` by zastavil i souběžné testy.
    $maintenance = new ArrayMaintenanceMode;
    $this->app->instance(MaintenanceMode::class, $maintenance);
    // Data jako z `php artisan down --retry=60` (bez `--render` a `--redirect`).
    $maintenance->activate(['except' => [], 'redirect' => null, 'retry' => 60, 'refresh' => null, 'secret' => null, 'status' => 503, 'template' => null]);

    $response = $this->getJson('/api/me');

    $response->assertStatus(503)->assertExactJson(['message' => 'Probíhá údržba. Zkus to za pár minut znovu.'])
        ->assertHeader('Retry-After', '60');
});

it('jiné stavy nesou dál vlastní text odmítnutí', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    CompanyDetailsApi::search($this, $token, $company, ['ico' => '12345678'])
        ->assertStatus(422)->assertExactJson(['code' => InvalidIco::CODE, 'message' => InvalidIco::create()->getMessage()]);
});
