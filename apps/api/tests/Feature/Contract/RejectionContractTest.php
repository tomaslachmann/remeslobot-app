<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Files\FileRejected;
use App\Domain\Rooms\ReceivedMessage;
use App\Domain\Users\SignIn\SignInRejected;
use App\Http\RateLimits;
use App\Http\Responses\ActionFailure;
use Dedoc\Scramble\Generator;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\Contract\Rejections\ActionResultEndpoint;
use Tests\Support\Contract\Rejections\ClosedGate;
use Tests\Support\Contract\Rejections\Gate;
use Tests\Support\Contract\Rejections\GateEndpoint;
use Tests\Support\Contract\Rejections\ServiceEndpoint;
use Tests\Support\Contract\Rejections\ThrowingEndpoint;
use Tests\Support\Contract\Rejections\VersionlessResultEndpoint;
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
        ApiContract::matches($response, $method, $path, $file);
    } finally {
        unlink($file);
    }
}

it('dokumentuje odmítnutí a validaci přihlášení i vyžádání kódu podle skutečné odpovědi', function () {
    $phone = SignIns::requestCode($this, 'zavolej mi')->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
    ApiContract::matches($phone, 'POST', '/auth/phone/code');
    $invalid = $this->postJson('/api/auth/phone/code', [])->assertUnprocessable()->assertJsonValidationErrors('phone');
    ApiContract::matches($invalid, 'POST', '/auth/phone/code');

    $phoneNumber = SignIns::freshPhone();
    SignIns::requestCode($this, $phoneNumber)->assertStatus(202);
    $wrongCode = SignIns::lastCode($phoneNumber) === '000000' ? '111111' : '000000';
    $wrong = SignIns::withCode($this, $phoneNumber, $wrongCode)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    ApiContract::matches($wrong, 'POST', '/auth/{method}');
    $validation = $this->postJson('/api/auth/phone', [])->assertUnprocessable();
    ApiContract::matches($validation, 'POST', '/auth/{method}');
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

it('409 má jen endpoint, jehož akce nese očekávanou verzi, a odkazuje na sdílené schéma odmítnutí', function () {
    Route::post('/api/test-versioned', ActionResultEndpoint::class);
    Route::post('/api/test-versionless', VersionlessResultEndpoint::class);
    $document = app(Generator::class)();

    $conflicts = collect($document['paths'])->flatMap(fn (array $operations, string $path) => collect($operations)
        ->filter(fn (array $operation) => isset($operation['responses']['409']))
        ->mapWithKeys(fn (array $operation, string $method) => ["{$method} {$path}" => $operation['responses']['409']['content']['application/json']['schema']]));

    expect($conflicts)->toHaveKeys(['post /test-versioned', 'put /companies/{company}/details', 'put /companies/{company}/details/from-register'])
        ->not->toHaveKey('post /test-versionless')
        ->not->toHaveKey('post /me/document-views')
        ->not->toHaveKey('put /companies/{company}/conversation/messages/{entry}')
        ->each->toBe(REJECTION_REF)
        ->and($document['paths']['/test-versionless']['post']['responses']['422']['content']['application/json']['schema'])->toBe(REJECTION_REF);
    $response = $this->postJson('/api/test-versionless')->assertStatus(422)->assertJsonPath('code', 'versionless_rejected');
    matchesGeneratedContract($document, $response, 'POST', '/test-versionless');
});

it('konflikt akce bez očekávané verze se za odmítnutí nevydává', function (Closure $reject) {
    expect(fn () => $reject(new Result(Outcome::Conflict, 'example', [], 'Jiná verze.')))
        ->toThrow(LogicException::class, 'Konflikt akce bez očekávané verze');
})->with([
    'ActionFailure' => [fn (Result $result) => ActionFailure::rejection($result)],
    'FileRejected' => [fn (Result $result) => FileRejected::fromResult($result, 'Soubor nelze smazat.')],
    'SignInRejected' => [fn (Result $result) => SignInRejected::fromResult($result)],
    'ReceivedMessage' => [fn (Result $result) => ReceivedMessage::fromResult($result)],
]);

it('odmítnutí z výsledku nese kód z dat, jinak záložní kód', function () {
    $coded = new Result(Outcome::Rejected, 'example', ['code' => 'file_attached'], 'Nejprve odeber přílohy.');
    $limited = new Result(Outcome::RejectedHardLimit, 'example', [], 'Strop.');

    expect(ActionFailure::rejection($coded)->reasonCode)->toBe('file_attached')
        ->and(ActionFailure::rejection($limited)->reasonCode)->toBe('rejected_hard_limit')
        ->and(FileRejected::fromResult($limited, 'Soubor nelze smazat.')->reasonCode)->toBe('file_rejected')
        ->and(SignInRejected::fromResult($limited)->reasonCode)->toBe('rejected_hard_limit');
});

it('429 je v kontraktu jednou s hlavičkou Retry-After a každá routa za limiterem na ni odkazuje, ať je zapsaný jakkoli', function () {
    $noContent = fn () => response()->noContent();
    Route::middlewareGroup('test-throttled', ['throttle:'.RateLimits::SIGN_IN]);
    Route::post('/api/test-throttled/alias', $noContent)->middleware('throttle:'.RateLimits::SIGN_IN);
    Route::post('/api/test-throttled/class', $noContent)->middleware(ThrottleRequests::using(RateLimits::SIGN_IN));
    Route::post('/api/test-throttled/group', $noContent)->middleware('test-throttled');
    Route::post('/api/test-throttled/foreign', $noContent)->middleware('throttle:60,1');
    $document = app(Generator::class)();

    $throttled = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/') && RateLimits::guards($route))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())->reject(fn (string $method) => $method === 'HEAD')
            ->mapWithKeys(fn (string $method) => [$method.' '.$route->uri() => $document['paths'][substr($route->uri(), 3)][strtolower($method)]['responses']['429'] ?? null]));

    expect($throttled)->toHaveKeys(['POST api/test-throttled/alias', 'POST api/test-throttled/class', 'POST api/test-throttled/group', 'POST api/auth/nonce'])
        ->not->toHaveKey('POST api/test-throttled/foreign')
        ->each->toBe(['$ref' => '#/components/responses/TooManyRequests']);
    expect($document['paths']['/test-throttled/foreign']['post']['responses'])->not->toHaveKey('429');
    $shared = $document['components']['responses']['TooManyRequests'];
    expect($shared['content']['application/json']['schema'])->toBe(REJECTION_REF)
        ->and($shared['headers']['Retry-After']['required'])->toBeTrue();
});
