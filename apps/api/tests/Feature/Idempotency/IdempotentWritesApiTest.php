<?php

use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Details\CompanyDetails;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Contracts;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Kontrakt;
use Tests\Support\Users\ReadableDocuments;

/*
 * Idempotenční klíč na zápisových endpointech z mobilu (#414) přes existující middleware
 * `idempotent` z #170. Bez platného klíče je 422 a nic se nezapíše; opakování se stejným klíčem
 * akci neprovede znovu a vrátí původní výsledek. Odpověď na návrh pokrývá ProposalsApiTest.
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    // Záznam rozhovoru `seq` 1, ať jde poslat Minule.
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/".Str::uuid7(), ['text' => 'Ahoj.'])->assertOk();
    $this->device = (string) Str::uuid7();
});

/**
 * Zápis, jak ho pošle telefon: metoda, cesta v kontraktu, adresa a platné tělo.
 *
 * @return array{method: string, path: string, uri: string, body: array<string, mixed>}
 */
function keyedWrite(mixed $test, string $endpoint): array
{
    $company = "/api/companies/{$test->company}";

    return match ($endpoint) {
        'details' => ['method' => 'PUT', 'path' => '/companies/{company}/details', 'uri' => "{$company}/details",
            'body' => ['name' => 'Jan Opakovaný', 'vat_payer' => false, 'version' => CompanyDetailsApi::version($test, $test->token, $test->company)]],
        'details/from-register' => ['method' => 'PUT', 'path' => '/companies/{company}/details/from-register', 'uri' => "{$company}/details/from-register",
            'body' => ['ico' => '08812349', 'version' => 1]],
        'conversation/seen' => ['method' => 'PUT', 'path' => '/companies/{company}/conversation/seen', 'uri' => "{$company}/conversation/seen", 'body' => ['seq' => 1]],
        'devices' => ['method' => 'PUT', 'path' => '/devices/{device}', 'uri' => "/api/devices/{$test->device}", 'body' => ['platform' => 'ios', 'push_token' => 'apns-1']],
        'document-views' => ['method' => 'POST', 'path' => '/me/document-views', 'uri' => '/api/me/document-views', 'body' => ReadableDocuments::privacyNotice()],
    };
}

/**
 * @param  array{method: string, uri: string, body: array<string, mixed>}  $write
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function sendWrite(mixed $test, array $write, array $headers): TestResponse
{
    return $test->withToken($test->token)->json($write['method'], $write['uri'], $write['body'], $headers);
}

/** Příkazy firmy i uživatele v záznamu příkazů, s klíčem `$key`, nebo všechny. */
function writeInvocations(mixed $test, ?string $key = null): int
{
    $count = fn (string $table) => DB::table($table)->when($key !== null, fn ($query) => $query->where('idempotency_key', $key))->count();

    return CompanyContext::run($test->company, fn () => $count('action_invocations'))
        + UserContext::run($test->userId, fn () => $count('user_action_invocations'));
}

const KEYED_ENDPOINTS = ['details', 'details/from-register', 'conversation/seen', 'devices', 'document-views'];

it('zápis bez platného klíče požadavku odmítne česky a nic nezapíše', function (string $endpoint, ?string $key) {
    $write = keyedWrite($this, $endpoint);
    $before = writeInvocations($this);

    $response = sendWrite($this, $write, $key === null ? [] : IdempotencyKey::header($key));

    $response->assertUnprocessable()->assertJsonPath('errors.Idempotency-Key.0', fn (string $message) => str_contains($message, 'klíč požadavku'));
    Kontrakt::odpovida($response, $write['method'], $write['path']);
    expect(writeInvocations($this))->toBe($before);
})->with(KEYED_ENDPOINTS)->with([
    'bez hlavičky' => [null],
    'není UUID' => ['klic-1'],
    'UUID jiné verze než 7' => [(string) Str::uuid()],
]);

it('opakování se stejným klíčem akci neprovede znovu a vrátí původní výsledek', function (string $endpoint) {
    $write = keyedWrite($this, $endpoint);
    $key = (string) Str::uuid7();

    $first = sendWrite($this, $write, IdempotencyKey::header($key));
    $retry = sendWrite($this, $write, IdempotencyKey::header(strtoupper($key)));

    expect($first->status())->toBeLessThan(300)
        ->and($retry->status())->toBe($first->status())
        ->and($retry->getContent())->toBe($first->getContent())
        ->and(writeInvocations($this, $key))->toBe(1);
    Kontrakt::odpovida($retry, $write['method'], $write['path']);
})->with(['details', 'conversation/seen', 'devices', 'document-views']);

it('stejný klíč s jiným obsahem je odmítnutí idempotency_key_reused a první zápis platí', function () {
    $write = keyedWrite($this, 'details');
    $key = (string) Str::uuid7();
    sendWrite($this, $write, IdempotencyKey::header($key))->assertOk();

    $changed = sendWrite($this, ['body' => ['name' => 'Jan Jiný'] + $write['body']] + $write, IdempotencyKey::header($key));

    $changed->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    Kontrakt::odpovida($changed, 'PUT', '/companies/{company}/details');
    expect($this->withToken($this->token)->getJson("/api/companies/{$this->company}/details")->json('name'))->toBe('Jan Opakovaný');
});

it('kontrakt má povinnou hlavičku klíče právě u rout za middlewarem idempotent', function () {
    $document = json_decode(Contracts::read('openapi.json'), true);
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/'));

    foreach ($routes as $route) {
        $keyed = RequireIdempotencyKey::guards($route);
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $parameters = $document['paths'][substr($route->uri(), 3)][strtolower($method)]['parameters'] ?? [];
            $header = array_values(array_filter($parameters, fn (array $parameter) => $parameter['in'] === 'header' && $parameter['name'] === RequireIdempotencyKey::HEADER));
            expect($header)->toHaveCount($keyed ? 1 : 0, "{$method} {$route->uri()}");
            if ($keyed) {
                expect($header[0]['required'])->toBeTrue()->and($header[0]['schema'])->toBe(['type' => 'string', 'format' => 'uuid']);
            }
        }
    }
});

it('opakování převzetí z registru vrátí uložený výsledek bez dotazu do registru, i když registr mezitím vypadl', function () {
    $register = Businesses::fake();
    $register->add(Businesses::praha());
    $lookups = 0;
    $register->onLookup(function () use (&$lookups) {
        $lookups++;
    });
    $write = ['body' => ['ico' => Businesses::PRAHA, 'version' => CompanyDetailsApi::version($this, $this->token, $this->company)]] + keyedWrite($this, 'details/from-register');
    $key = (string) Str::uuid7();
    $first = sendWrite($this, $write, IdempotencyKey::header($key))->assertOk();

    $register->unavailable();
    $retry = sendWrite($this, $write, IdempotencyKey::header($key));

    $retry->assertOk();
    expect($retry->getContent())->toBe($first->getContent())
        ->and($lookups)->toBe(1)
        ->and(writeInvocations($this, $key))->toBe(1);
    Kontrakt::odpovida($retry, 'PUT', '/companies/{company}/details/from-register');
});

it('stejný klíč převzetí z registru s jiným IČO nebo verzí je odmítnutí idempotency_key_reused bez dotazu do registru', function (array $changed) {
    $register = Businesses::fake();
    $register->add(Businesses::praha(), Businesses::lhota());
    $write = ['body' => ['ico' => Businesses::PRAHA, 'version' => CompanyDetailsApi::version($this, $this->token, $this->company)]] + keyedWrite($this, 'details/from-register');
    $key = (string) Str::uuid7();
    sendWrite($this, $write, IdempotencyKey::header($key))->assertOk();
    $lookups = 0;
    $register->onLookup(function () use (&$lookups) {
        $lookups++;
    });

    $reused = sendWrite($this, ['body' => $changed + $write['body']] + $write, IdempotencyKey::header($key));

    $reused->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    expect($lookups)->toBe(0);
})->with([
    'jiné IČO' => [['ico' => Businesses::LHOTA]],
    'jiná verze' => [['version' => 99]],
]);

it('opakování konfliktu z registru vrátí původní 409 i při výpadku registru', function () {
    $register = Businesses::fake();
    $register->add(Businesses::praha(), Businesses::lhota());
    $lookups = 0;
    $register->onLookup(function () use (&$lookups) {
        $lookups++;
    });
    $write = ['body' => ['ico' => Businesses::PRAHA, 'version' => 99]] + keyedWrite($this, 'details/from-register');
    $key = (string) Str::uuid7();
    $first = sendWrite($this, $write, IdempotencyKey::header($key))->assertStatus(409);
    $register->unavailable();

    $retry = sendWrite($this, $write, IdempotencyKey::header(strtoupper($key)));

    $retry->assertStatus(409)->assertExactJson($first->json());
    expect($lookups)->toBe(1)->and(writeInvocations($this, $key))->toBe(1);
    Kontrakt::odpovida($retry, 'PUT', '/companies/{company}/details/from-register');
    foreach ([['ico' => Businesses::LHOTA], ['version' => 100]] as $changed) {
        sendWrite($this, ['body' => $changed + $write['body']] + $write, IdempotencyKey::header($key))
            ->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    }
    expect($lookups)->toBe(1);
});

it('rozpracované převzetí nepřehraje a před dalším pokusem se ptá registru', function () {
    $key = (string) Str::uuid7();
    $register = Businesses::fake();
    $register->add(Businesses::praha());
    $action = new ConfirmCompanyDetails(CompanyDetails::fromRegister(Businesses::praha()), 1);
    CompanyContext::run($this->company, function () use ($key, $action) {
        DB::select("select set_config('app.in_action', ?, true)", [$this->company]);
        DB::table('action_invocations')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $this->company,
            'actor_kind' => 'tradesman', 'actor_id' => $this->userId,
            'command_type' => ConfirmCompanyDetails::class, 'input' => json_encode(get_object_vars($action)),
            'idempotency_key' => $key, 'outcome' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::select("select set_config('app.in_action', '', true)");
    });
    $lookups = 0;
    $register->onLookup(function () use (&$lookups) {
        $lookups++;
    });

    sendWrite($this, keyedWrite($this, 'details/from-register'), IdempotencyKey::header($key))
        ->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    expect($lookups)->toBe(1)->and(writeInvocations($this, $key))->toBe(1);
});
