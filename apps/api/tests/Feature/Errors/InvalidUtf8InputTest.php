<?php

use App\Http\Middleware\Input\RequireValidUtf8;
use Dedoc\Scramble\Generator;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;

/*
 * Hranice vstupu API (#920): neplatné UTF-8 v dotazu nebo v těle je chyba klienta, 422 s kódem
 * podle kontraktu, nikdy 500 ani tiše prázdné tělo. Platná čeština hranicí projde. Cestu hlídá
 * framework (400, GenericErrorMessagesTest).
 */

const INVALID_UTF8_BODY = ['code' => RequireValidUtf8::CODE, 'message' => RequireValidUtf8::MESSAGE];

/** Výpis záznamů přihrádky s dotazem tak, jak přišel, bez kódování v testu. */
function invalidUtf8Records(mixed $test, string $query): TestResponse
{
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($test);

    return $test->withToken($token)->getJson("/api/companies/{$company}/drawer/records?{$query}");
}

/** Žádost o kód s tělem JSON tak, jak přišlo, bez kódování v testu. */
function invalidUtf8PhoneCodeJson(mixed $test, string $json): TestResponse
{
    return $test->call('POST', '/api/auth/phone/code', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $json);
}

/** Žádost o kód s tělem formuláře. */
function invalidUtf8PhoneCodeForm(mixed $test, string $phone): TestResponse
{
    return $test->post('/api/auth/phone/code', ['phone' => $phone], ['Accept' => 'application/json']);
}

it('neplatné UTF-8 v dotazu odmítne jako 422 podle kontraktu, i v klíči a ve vnořeném poli', function (string $query) {
    $response = invalidUtf8Records($this, $query)->assertStatus(422)->assertExactJson(INVALID_UTF8_BODY);

    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/records');
})->with([
    'hodnota filtru' => ['kind=jobs&filters[state]=%FF'],
    'druh' => ['kind=%FF'],
    'klíč' => ['kind=jobs&%C3%28=1'],
]);

it('platná čeština v dotazu hranicí projde až k ověření filtru', function () {
    invalidUtf8Records($this, 'kind=jobs&filters[state]='.rawurlencode('rozdělané'))
        ->assertStatus(422)->assertJsonPath('code', 'invalid_record_filter');
});

it('neplatné UTF-8 v těle JSON i formuláře odmítne jako 422 podle kontraktu', function (TestResponse $response) {
    $response->assertStatus(422)->assertExactJson(INVALID_UTF8_BODY);

    ApiContract::matches($response, 'POST', '/auth/phone/code');
})->with([
    'JSON' => [fn () => invalidUtf8PhoneCodeJson($this, "{\"phone\":\"zavolej mi \xFF\"}")],
    'klíč v JSON' => [fn () => invalidUtf8PhoneCodeJson($this, "{\"ph\xC3\x28ne\":\"+420777000111\"}")],
    'formulář' => [fn () => invalidUtf8PhoneCodeForm($this, "zavolej mi \xFF")],
]);

it('platná čeština v těle JSON i formuláře hranicí projde až k ověření čísla', function (TestResponse $response) {
    $response->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
})->with([
    'JSON' => [fn () => invalidUtf8PhoneCodeJson($this, '{"phone":"zavolej mi příští týden"}')],
    'formulář' => [fn () => invalidUtf8PhoneCodeForm($this, 'zavolej mi příští týden')],
]);

it('binární soubor ve formuláři ani tělo, které není JSON, hranice neodmítne', function () {
    // Testovací routa ve skupině `api`: vrátí, kolik bajtů souboru a těla dostala.
    Route::post('/api/test-binary', fn (Request $request) => response()->json([
        'file' => $request->file('photo')?->getSize(),
        'body' => strlen($request->getContent()),
    ]))->middleware('api');
    $binary = "\xFF\xD8\xFF\xC3\x28\x00";

    $this->post('/api/test-binary', ['note' => 'fotka z koupelny', 'photo' => UploadedFile::fake()->createWithContent('koupelna.jpg', $binary)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('file', strlen($binary));
    $this->call('POST', '/api/test-binary', server: ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], content: $binary)
        ->assertOk()->assertJsonPath('body', strlen($binary));
});

it('stav výlohy pro gateway má stejnou hranici a odmítne podle kontraktu', function () {
    $response = $this->getJson('/api/storefront/podlahy-hajek/live?after=%FF')->assertStatus(422)->assertExactJson(INVALID_UTF8_BODY);

    ApiContract::matches($response, 'GET', '/storefront/{slug}/live');
});

it('každá routa API má v kontraktu 422 s odmítnutím s kódem', function () {
    $document = app(Generator::class)();

    $missing = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/'))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())->reject(fn (string $method) => $method === 'HEAD')
            ->map(fn (string $method) => [$method, substr($route->uri(), 3)]))
        ->reject(fn (array $operation) => str_contains(
            json_encode($document['paths'][$operation[1]][strtolower($operation[0])]['responses']['422'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            '#/components/schemas/Rejection',
        ))
        ->map(fn (array $operation) => implode(' ', $operation));

    expect($missing->all())->toBe([]);
});
