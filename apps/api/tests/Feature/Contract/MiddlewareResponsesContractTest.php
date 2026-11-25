<?php

use App\Http\Middleware\ActForCompanyWithoutTransaction;
use App\Http\Middleware\AuthenticateUser;
use Dedoc\Scramble\Generator;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Http\IdempotencyKey;

/*
 * Odmítnutí z middleware routy (#354): za `user` neplatný token 401, za `company` cizí firma 404.
 * Kontrakt je popisuje u každé routy za tím middlewarem, ať je zapsaný jakkoli, a skutečná
 * odpověď API mu odpovídá.
 */

const UNAUTHENTICATED_REF = ['$ref' => '#/components/responses/AuthenticationException'];
const FOREIGN_COMPANY_REF = ['$ref' => '#/components/responses/NotFoundHttpException'];

/** Testovací routy s `user` zapsaným aliasem, třídou i skupinou, za `user` + `company` a veřejná. */
function registerGuardedTestRoutes(): void
{
    $noContent = fn () => response()->noContent();
    Route::middlewareGroup('test-guarded', ['user']);
    Route::post('/api/test-guarded/alias', $noContent)->middleware('user');
    Route::post('/api/test-guarded/class', $noContent)->middleware(AuthenticateUser::class);
    Route::post('/api/test-guarded/group', $noContent)->middleware('test-guarded');
    Route::post('/api/test-guarded/company/{company}', $noContent)->middleware(['user', 'company']);
    Route::post('/api/test-guarded/public', $noContent);
}

it('odhlášený token dostane 401 podle kontraktu u routy za `user`, `company` i bez transakce', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->deleteJson('/api/auth/token')->assertNoContent();

    ApiContract::matches($this->withToken($token)->getJson('/api/me')->assertUnauthorized(), 'GET', '/me');
    ApiContract::matches($this->withToken($token)->getJson("/api/companies/{$company}")->assertUnauthorized(), 'GET', '/companies/{company}');
    ApiContract::matches(
        CompanyDetailsApi::search($this, $token, $company, ['name' => 'Jan'])->assertUnauthorized(),
        'POST', '/companies/{company}/business-register/search',
    );
});

it('cizí firma dostane 404 podle kontraktu u routy za `company` i bez transakce', function () {
    ['token' => $token] = CompanyDetailsApi::owner($this);
    ['company' => $foreign] = CompanyDetailsApi::owner($this);
    $entry = (string) Str::uuid7();

    ApiContract::matches($this->withToken($token)->getJson("/api/companies/{$foreign}")->assertNotFound(), 'GET', '/companies/{company}');
    ApiContract::matches(
        $this->withToken($token)->putJson("/api/companies/{$foreign}/details", ['name' => 'Cizí', 'vat_payer' => false, 'registry_entry' => null, 'version' => 1], IdempotencyKey::header())->assertNotFound(),
        'PUT', '/companies/{company}/details',
    );
    ApiContract::matches(
        $this->withToken($token)->putJson("/api/companies/{$foreign}/conversation/messages/{$entry}", ['text' => 'Ahoj'])->assertNotFound(),
        'PUT', '/companies/{company}/conversation/messages/{entry}',
    );
    ApiContract::matches(
        CompanyDetailsApi::search($this, $token, $foreign, ['name' => 'Jan'])->assertNotFound(),
        'POST', '/companies/{company}/business-register/search',
    );
});

it('každá routa za `user` má v kontraktu 401 a za `company` 404, ať je middleware zapsaný jakkoli', function () {
    registerGuardedTestRoutes();
    $document = app(Generator::class)();

    // Očekávání z aliasů na routě, ne z mechanismu, který kontrakt píše.
    $guarded = fn (array $aliases) => collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/') && array_intersect($aliases, $route->gatherMiddleware()) !== [])
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())->reject(fn (string $method) => $method === 'HEAD')
            ->mapWithKeys(fn (string $method) => [$method.' '.$route->uri() => $document['paths'][substr($route->uri(), 3)][strtolower($method)]['responses']]));
    $unauthenticated = $guarded(['user', 'test-guarded', AuthenticateUser::class, 'company.without_transaction']);
    $foreignCompany = $guarded(['company', 'company.without_transaction']);

    expect($unauthenticated->keys())->toContain('POST api/test-guarded/alias', 'POST api/test-guarded/class', 'POST api/test-guarded/group', 'GET api/me', 'DELETE api/auth/token')
        ->and($unauthenticated->map(fn (array $responses) => $responses['401'] ?? null))->each->toBe(UNAUTHENTICATED_REF)
        ->and($foreignCompany->keys())->toContain('POST api/test-guarded/company/{company}', 'GET api/companies/{company}', 'POST api/companies/{company}/business-register/search')
        ->and($foreignCompany->map(fn (array $responses) => $responses['404'] ?? null))->each->toBe(FOREIGN_COMPANY_REF)
        ->and($document['paths']['/test-guarded/alias']['post']['responses'])->not->toHaveKey('404')
        ->and($document['paths']['/test-guarded/public']['post']['responses'])->not->toHaveKeys(['401', '404'])
        ->and($document['paths']['/health']['get']['responses'])->not->toHaveKeys(['401', '404']);
    expect($document['components']['responses']['AuthenticationException']['content']['application/json']['schema'])->toBe([
        'type' => 'object',
        'properties' => ['message' => ['type' => 'string', 'description' => 'Error overview.']],
        'required' => ['message'],
    ]);
});

it('operace má 401, právě když nemá `security: []`: token vyžaduje přesně ta, kterou middleware odmítne', function () {
    registerGuardedTestRoutes();
    $document = app(Generator::class)();

    expect($document['security'])->toBe([['http' => []]])
        ->and($document['paths']['/test-guarded/class']['post'])->not->toHaveKey('security')
        ->and($document['paths']['/test-guarded/group']['post'])->not->toHaveKey('security')
        ->and($document['paths']['/companies/{company}/business-register/search']['post'])->not->toHaveKey('security')
        ->and($document['paths']['/test-guarded/public']['post']['security'])->toBe([]);
    foreach ($document['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            expect(array_key_exists('401', $operation['responses']))->toBe(($operation['security'] ?? null) !== [], "{$method} {$path}");
        }
    }
});

it('složené middleware bez transakce hlásí svá odmítnutí i bez vytvořeného HTTP kernelu', function () {
    expect(app()->resolved(HttpKernel::class))->toBeFalse()
        ->and(ActForCompanyWithoutTransaction::rejections())->toBe([AuthenticationException::class, NotFoundHttpException::class]);
});

it('jiné tělo stejného stavu, než vrací middleware, export shodí místo tichého přepsání', function () {
    Route::post('/api/test-guarded/own-404/{company}', fn () => response()->json(['code' => 'gone', 'message' => 'Pryč.'], 404))
        ->middleware(['user', 'company']);

    expect(fn () => app(Generator::class)())->toThrow(LogicException::class, 'už má jiné tělo odpovědi 404');
});

it('stejné tělo jako middleware vedle jiného těla stavu, který se neslučuje, export shodí', function () {
    // Sonda z review #428 (S2): 404 middleware i 404 `gone` z kontroleru; serializace by jedno tělo ztratila.
    Route::post('/api/test-guarded/mixed-404/{company}', function () {
        if (request()->boolean('missing')) {
            abort(404);
        }

        return response()->json(['code' => 'gone', 'message' => 'Pryč.'], 404);
    })->middleware(['user', 'company']);

    expect(fn () => app(Generator::class)())->toThrow(LogicException::class, 'už má jiné tělo odpovědi 404');
});

it('stav, který operace popisuje tělem middleware i odmítnutím kontroleru, export neshodí a popíše obě', function () {
    // Údaje firmy za `idempotent` (#414): 422 validace klíče vedle 422 odmítnutí `invalid_ico` z kontroleru.
    $document = app(Generator::class)();

    expect($document['paths']['/companies/{company}/details']['put']['responses']['422']['content']['application/json']['schema']['anyOf'])->toBe([
        ['$ref' => '#/components/schemas/ValidationError'], ['$ref' => '#/components/schemas/Rejection'],
    ]);
});
