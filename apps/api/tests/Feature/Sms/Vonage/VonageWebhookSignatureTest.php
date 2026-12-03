<?php

use App\Http\Responses\GenericErrorMessages;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Podepsané webhooky Vonage (#1033): JWT HS256 tajemstvím podpisu, `payload_hash` = SHA-256 těla,
 * `iat` nejvýš 5 minut. Odmítnutí je 401 s obecným textem a kontroler se nespustí, takže nic nezapíše.
 * Tajemství je vygenerované v testu, ne skutečné.
 */

const VONAGE_TEST_URI = '/api/test-vonage/webhook';
const VONAGE_TEST_BODY = '{"channel":"sms","message_uuid":"aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee","to":"420700000000","from":"420600000000","text":"Dobrý den"}';

beforeEach(function () {
    $this->secret = bin2hex(random_bytes(32));
    config(['vonage.signature_secret' => $this->secret]);
    $this->reached = 0;
    $test = $this;
    Route::post(VONAGE_TEST_URI, function () use ($test) {
        $test->reached++;

        return response()->noContent();
    })->middleware('vonage.signed');
});

/** @param  array<string, mixed>  $claims  přepíše nebo (s `null`) vynechá claim platného tokenu */
function vonageToken(string $secret, array $claims = [], string $body = VONAGE_TEST_BODY, string $algorithm = 'HS256'): string
{
    $payload = array_filter([
        'iat' => time(),
        'jti' => (string) Str::uuid(),
        'iss' => 'Vonage',
        'payload_hash' => hash('sha256', $body),
        'api_key' => 'abcd1234',
        'application_id' => (string) Str::uuid(),
        ...$claims,
    ], fn (mixed $value) => $value !== null);

    return JWT::encode($payload, $secret, $algorithm);
}

/** Webhook se syrovým tělem a hlavičkou `Authorization` (bez ní, když je `null`). */
function postVonageWebhook(mixed $test, ?string $authorization, string $body = VONAGE_TEST_BODY): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($authorization !== null) {
        $server['HTTP_AUTHORIZATION'] = $authorization;
    }

    return $test->call('POST', VONAGE_TEST_URI, [], [], [], $server, $body);
}

function assertVonageRejected(mixed $test, TestResponse $response): void
{
    $response->assertUnauthorized()->assertExactJson(['message' => GenericErrorMessages::MESSAGES[401]]);
    expect($test->reached)->toBe(0);
}

it('platný podpis pustí webhook ke kontroleru', function () {
    postVonageWebhook($this, 'Bearer '.vonageToken($this->secret))->assertNoContent();

    expect($this->reached)->toBe(1);
});

it('podpis starý skoro 5 minut ještě projde', function () {
    postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => time() - 290]))->assertNoContent();

    expect($this->reached)->toBe(1);
});

it('chybějící hlavička Authorization vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, null));
});

it('token bez Bearer nebo nesmyslný token vrátí 401 bez zápisu', function (string $authorization) {
    assertVonageRejected($this, postVonageWebhook($this, $authorization));
})->with([
    'prázdný Bearer' => ['Bearer '],
    'nesmysl' => ['Bearer abc.def.ghi'],
    'jiné schéma' => ['Basic '.base64_encode('a:b')],
]);

it('token podepsaný cizím tajemstvím vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken(bin2hex(random_bytes(32)))));
});

it('token s jiným algoritmem než HS256 vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, algorithm: 'HS512')));
});

it('token bez podpisu (alg none) vrátí 401 bez zápisu', function () {
    $encode = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');
    $token = $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode(['iat' => time(), 'payload_hash' => hash('sha256', VONAGE_TEST_BODY)]).'.';

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token));
});

it('iat starší než 5 minut vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => time() - 301])));
});

it('iat z budoucnosti nebo chybějící iat vrátí 401 bez zápisu', function (?int $offset) {
    $iat = $offset === null ? null : time() + $offset;

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => $iat])));
})->with(['z budoucnosti' => [60], 'chybí' => [null]]);

it('pozměněné tělo vrátí 401 bez zápisu', function () {
    $token = vonageToken($this->secret);

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token, str_replace('Dobrý den', 'Zaplaťte', VONAGE_TEST_BODY)));
});

it('chybějící nebo cizí payload_hash vrátí 401 bez zápisu', function (?string $hash) {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['payload_hash' => $hash])));
})->with(['chybí' => [null], 'cizí' => [hash('sha256', 'jiné tělo')]]);

it('bez nastaveného tajemství podpisu webhook nic nepřijme', function (?string $secret) {
    $token = vonageToken($this->secret);
    config(['vonage.signature_secret' => $secret]);

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token));
})->with(['nenastavené' => [null], 'prázdné' => ['']]);
