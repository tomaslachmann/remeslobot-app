<?php

use App\Domain\Sms\Vonage\SignatureRejection;
use App\Http\Responses\GenericErrorMessages;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Podepsané webhooky Vonage (#1033): JWT HS256 tajemstvím podpisu, `payload_hash` = SHA-256 těla,
 * `iat` nejvýš 5 minut staré a nejvýš 30 s v budoucnu. Odmítnutí je 401 s obecným textem,
 * kontroler se nespustí (nic nezapíše) a do logu jde jen kód důvodu. Chyba konfigurace se v logu
 * od útoku liší. Tajemství je vygenerované v testu, ne skutečné.
 */

const VONAGE_TEST_URI = '/api/test-vonage/webhook';
const VONAGE_TEST_BODY = '{"channel":"sms","message_uuid":"aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee","to":"420700000000","from":"420600000000","text":"Dobrý den"}';

afterEach(function () {
    JWT::$timestamp = null;
});

beforeEach(function () {
    $this->secret = bin2hex(random_bytes(32));
    config(['vonage.signature_secret' => $this->secret]);
    $this->reached = 0;
    $this->logged = [];
    $test = $this;
    Log::listen(function (MessageLogged $message) use ($test) {
        $test->logged[] = $message;
    });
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

/** Zastaví hodiny aplikace i knihovny JWT na téže vteřině, ať hrany okna nezávisí na běhu testu. */
function vonageFrozenNow(mixed $test): int
{
    $now = time();
    $test->travelTo(CarbonImmutable::createFromTimestamp($now));
    JWT::$timestamp = $now;

    return $now;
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

/** 401 s obecným textem, kontroler se nespustil a v logu je jen kód důvodu. */
function assertVonageRejected(mixed $test, TestResponse $response, SignatureRejection $reason): void
{
    $response->assertUnauthorized()->assertExactJson(['message' => GenericErrorMessages::MESSAGES[401]]);
    expect($test->reached)->toBe(0);
    $rejections = array_values(array_filter($test->logged, fn (MessageLogged $m) => $m->message === 'Webhook Vonage odmítnut.'));
    expect($rejections)->toHaveCount(1)
        ->and($rejections[0]->context)->toBe(['reason' => $reason->value]);
}

it('platný podpis pustí webhook ke kontroleru', function () {
    postVonageWebhook($this, 'Bearer '.vonageToken($this->secret))->assertNoContent();

    expect($this->reached)->toBe(1)->and($this->logged)->toBe([]);
});

it('iat v okně projde: skoro 5 minut staré i 10 s v budoucnu', function (int $offset) {
    postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => time() + $offset]))->assertNoContent();

    expect($this->reached)->toBe(1);
})->with(['skoro 5 minut staré' => [-290], '10 s v budoucnu' => [10]]);

it('chybějící hlavička Authorization vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, null), SignatureRejection::MissingToken);
});

it('token bez Bearer nebo nesmyslný token vrátí 401 bez zápisu', function (string $authorization, SignatureRejection $reason) {
    assertVonageRejected($this, postVonageWebhook($this, $authorization), $reason);
})->with([
    'prázdný Bearer' => ['Bearer ', SignatureRejection::MissingToken],
    'nesmysl' => ['Bearer abc.def.ghi', SignatureRejection::MalformedToken],
    'jiné schéma' => ['Basic '.base64_encode('a:b'), SignatureRejection::MissingToken],
]);

it('token podepsaný cizím tajemstvím vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken(bin2hex(random_bytes(32)))), SignatureRejection::BadSignature);
});

it('token s jiným algoritmem než HS256 vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, algorithm: 'HS512')), SignatureRejection::MalformedToken);
});

it('token bez podpisu (alg none) vrátí 401 bez zápisu', function () {
    $encode = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');
    $token = $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode(['iat' => time(), 'payload_hash' => hash('sha256', VONAGE_TEST_BODY)]).'.';

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token), SignatureRejection::MalformedToken);
});

it('iat starší než 5 minut vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => time() - 301])), SignatureRejection::StaleIat);
});

it('iat víc než 30 s v budoucnu vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => time() + 60])), SignatureRejection::FutureIat);
});

it('iat z budoucnosti s nbf nebo exp neprojde ani v okně', function (string $claim) {
    $token = vonageToken($this->secret, ['iat' => time() + 10, $claim => time() + 3600]);

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token), SignatureRejection::FutureIat);
})->with(['nbf' => ['nbf'], 'exp' => ['exp']]);

it('hrany okna iat: přesně +30 s a −300 s projde', function (int $offset) {
    $now = vonageFrozenNow($this);

    postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => $now + $offset]))->assertNoContent();
})->with(['+30 s' => [30], '−300 s' => [-300]]);

it('hrany okna iat: +31 s a −301 s neprojde', function (int $offset, SignatureRejection $reason) {
    $now = vonageFrozenNow($this);

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => $now + $offset])), $reason);
})->with(['+31 s' => [31, SignatureRejection::FutureIat], '−301 s' => [-301, SignatureRejection::StaleIat]]);

it('nepodepsaný token s hlavičkou, na které knihovna spadne typem, vrátí 401 bez výjimky v logu', function (array $header) {
    $encode = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$encode($header).'.e30.x'), SignatureRejection::MalformedToken);
    expect(array_filter($this->logged, fn (MessageLogged $m) => isset($m->context['exception'])))->toBe([]);
})->with(['kid jako pole' => [['alg' => 'HS256', 'kid' => []]], 'alg jako pole' => [['alg' => [1]]]]);

it('chybějící iat vrátí 401 bez zápisu', function () {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['iat' => null])), SignatureRejection::MissingIat);
});

it('pozměněné tělo vrátí 401 bez zápisu', function () {
    $token = vonageToken($this->secret);

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token, str_replace('Dobrý den', 'Zaplaťte', VONAGE_TEST_BODY)), SignatureRejection::PayloadHashMismatch);
});

it('chybějící, cizí nebo jinak tvarovaný payload_hash vrátí 401 bez zápisu', function (?string $hash, SignatureRejection $reason) {
    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['payload_hash' => $hash])), $reason);
})->with([
    'chybí' => [null, SignatureRejection::PayloadHashInvalid],
    'base64 místo hex' => [base64_encode(hash('sha256', VONAGE_TEST_BODY, true)), SignatureRejection::PayloadHashInvalid],
    'cizí' => [hash('sha256', 'jiné tělo'), SignatureRejection::PayloadHashMismatch],
]);

it('hash velkými písmeny projde', function () {
    postVonageWebhook($this, 'Bearer '.vonageToken($this->secret, ['payload_hash' => strtoupper(hash('sha256', VONAGE_TEST_BODY))]))->assertNoContent();
});

it('bez platného tajemství podpisu webhook nic nepřijme a chyba konfigurace jde do logu jednou', function (?string $secret) {
    $token = vonageToken($this->secret);
    config(['vonage.signature_secret' => $secret]);

    assertVonageRejected($this, postVonageWebhook($this, 'Bearer '.$token), SignatureRejection::NotConfigured);
    postVonageWebhook($this, 'Bearer '.$token)->assertUnauthorized();

    $critical = array_values(array_filter($this->logged, fn (MessageLogged $m) => $m->level === 'critical'));
    expect($critical)->toHaveCount(1)
        ->and($critical[0]->message)->toContain('VONAGE_SIGNATURE_SECRET');
})->with(['nenastavené' => [null], 'prázdné' => [''], 'kratší než 32 bajtů' => ['kratke-tajemstvi-31-bajtu-xxxxx']]);

it('log neobsahuje tajemství, token ani tělo', function () {
    $short = 'kratke-tajemstvi-31-bajtu-xxxxx';
    $tokens = [vonageToken($this->secret, ['iat' => time() - 301]), vonageToken(bin2hex(random_bytes(32)))];
    foreach ($tokens as $token) {
        postVonageWebhook($this, 'Bearer '.$token)->assertUnauthorized();
    }
    config(['vonage.signature_secret' => $short]);
    postVonageWebhook($this, 'Bearer '.$tokens[0])->assertUnauthorized();

    $logged = json_encode(array_map(fn (MessageLogged $m) => [$m->message, $m->context], $this->logged), JSON_UNESCAPED_UNICODE);
    expect($this->logged)->toHaveCount(4);
    foreach ([$this->secret, $short, 'Dobrý den', ...$tokens, ...array_map(fn (string $t) => explode('.', $t)[2], $tokens)] as $secretValue) {
        expect($logged)->not->toContain($secretValue);
    }
});
