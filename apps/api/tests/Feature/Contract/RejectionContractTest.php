<?php

use Dedoc\Scramble\Generator;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Contract\Rejections\ActionResultEndpoint;
use Tests\Support\Contract\Rejections\ClosedGate;
use Tests\Support\Contract\Rejections\Gate;
use Tests\Support\Contract\Rejections\GateEndpoint;
use Tests\Support\Contract\Rejections\ServiceEndpoint;
use Tests\Support\Contract\Rejections\ThrowingEndpoint;
use Tests\Support\Kontrakt;
use Tests\Support\Users\SignIns;

const REJECTION_REF = ['$ref' => '#/components/schemas/Rejection'];

/**
 * Ověří odpověď proti kontraktu, který Scramble právě vygeneroval (i s routami jen pro test).
 *
 * @param  array<string, mixed>  $document
 * @param  TestResponse<Response>  $response
 */
function matchesGeneratedContract(array $document, TestResponse $response, string $method, string $path): void
{
    $file = tempnam(sys_get_temp_dir(), 'rejection-contract-');
    try {
        file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
        Kontrakt::odpovida($response, $method, $path, $file);
    } finally {
        unlink($file);
    }
}

it('dokumentuje odmítnutí a validaci přihlášení i vyžádání kódu podle skutečné odpovědi', function () {
    $phone = SignIns::requestCode($this, 'zavolej mi')->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
    Kontrakt::odpovida($phone, 'POST', '/auth/phone/code');
    $invalid = $this->postJson('/api/auth/phone/code', [])->assertUnprocessable()->assertJsonValidationErrors('phone');
    Kontrakt::odpovida($invalid, 'POST', '/auth/phone/code');

    $phoneNumber = SignIns::freshPhone();
    SignIns::requestCode($this, $phoneNumber)->assertStatus(202);
    $wrongCode = SignIns::lastCode($phoneNumber) === '000000' ? '111111' : '000000';
    $wrong = SignIns::withCode($this, $phoneNumber, $wrongCode)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    Kontrakt::odpovida($wrong, 'POST', '/auth/{method}');
    $validation = $this->postJson('/api/auth/phone', [])->assertUnprocessable();
    Kontrakt::odpovida($validation, 'POST', '/auth/{method}');
});

it('nový endpoint s odmítnutím dostane sdílené schéma sám, ať odmítnutí vznikne kdekoli', function (string $endpoint, string $code) {
    app()->bind(Gate::class, ClosedGate::class);
    Route::post('/api/test-rejection', $endpoint);
    $document = app(Generator::class)();

    $rejected = $document['paths']['/test-rejection']['post']['responses']['422'];
    expect($rejected['content']['application/json']['schema'])->toBe(REJECTION_REF)
        ->and($rejected['description'])->toBe('Odmítnutí s kódem (`code`).');
    $response = $this->postJson('/api/test-rejection')->assertStatus(422)->assertJsonPath('code', $code);
    matchesGeneratedContract($document, $response, 'POST', '/test-rejection');
})->with([
    'výjimka přímo v kontroleru' => [ThrowingEndpoint::class, 'direct_rejected'],
    'výsledek akce bez výjimky' => [ActionResultEndpoint::class, 'action_rejected'],
    'výjimka z volané konkrétní třídy' => [ServiceEndpoint::class, 'service_rejected'],
    'výjimka z varianty za rozhraním registru' => [GateEndpoint::class, 'gate_rejected'],
]);

it('validace a odmítnutí 422 jsou dva odkazy na sdílená schémata s popisem obou', function () {
    $document = app(Generator::class)();

    $response = $document['paths']['/auth/phone/code']['post']['responses']['422'];
    expect($response['content']['application/json']['schema'])->toBe(['anyOf' => [
        ['$ref' => '#/components/schemas/ValidationError'],
        REJECTION_REF,
    ]])->and($response['description'])->toBe('Neplatný vstup (`errors`) nebo odmítnutí s kódem (`code`).');
});

it('409 odkazuje na sdílené schéma odmítnutí', function () {
    $document = app(Generator::class)();

    $conflicts = collect($document['paths'])->flatMap(fn (array $operations, string $path) => collect($operations)
        ->filter(fn (array $operation) => isset($operation['responses']['409']))
        ->mapWithKeys(fn (array $operation, string $method) => ["{$method} {$path}" => $operation['responses']['409']['content']['application/json']['schema']]));

    expect($conflicts)->not->toBeEmpty()->each->toBe(REJECTION_REF);
});

it('429 je v kontraktu jednou s hlavičkou Retry-After a každá routa za limiterem na ni odkazuje', function () {
    Route::post('/api/test-throttled', fn () => response()->noContent())->middleware('throttle:sign-in');
    $document = app(Generator::class)();

    $throttled = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/')
            && collect($route->gatherMiddleware())->contains(fn (mixed $middleware) => is_string($middleware) && str_starts_with($middleware, 'throttle:')))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())->reject(fn (string $method) => $method === 'HEAD')
            ->mapWithKeys(fn (string $method) => [$method.' '.$route->uri() => $document['paths'][substr($route->uri(), 3)][strtolower($method)]['responses']['429'] ?? null]));

    expect($throttled)->toHaveKey('POST api/test-throttled')->each->toBe(['$ref' => '#/components/responses/TooManyRequests']);
    $shared = $document['components']['responses']['TooManyRequests'];
    expect($shared['content']['application/json']['schema'])->toBe(REJECTION_REF)
        ->and($shared['headers']['Retry-After']['required'])->toBeTrue();
});
