<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\Users\IdentityTokens;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

beforeEach(fn () => IdentityTokens::fake());

/** Nonce ze serveru, jak si ho aplikace vyžádá před přihlášením. */
function serverNonce(TestCase $test): string
{
    $response = $test->postJson('/api/auth/nonce')->assertCreated();
    ApiContract::matches($response, 'POST', '/auth/nonce');

    return (string) $response->json('nonce');
}

/**
 * @param  list<string>  $consents
 * @return TestResponse<Response>
 */
function providerRequest(TestCase $test, string $provider, string $idToken, string $nonce, array $consents = SignIns::CONSENTS, ?string $name = null)
{
    return $test->postJson("/api/auth/{$provider}", ['id_token' => $idToken, 'nonce' => $nonce, 'device' => SignIns::device(), ...SignIns::acceptance($consents), 'name' => $name]);
}

/**
 * Přihlášení přes poskytovatele s čerstvým nonce ze serveru.
 *
 * @param  array<string, mixed>  $claims
 * @param  list<string>  $consents
 * @return TestResponse<Response>
 */
function viaProvider(TestCase $test, string $provider, string $subject, array $claims = [], array $consents = SignIns::CONSENTS, ?string $name = null)
{
    $nonce = serverNonce($test);

    return providerRequest($test, $provider, IdentityTokens::for($provider, $subject, $nonce, $claims), $nonce, $consents, $name);
}

it('po registraci přes poskytovatele chybí jen telefon a jde doplnit kódem z SMS', function (string $provider) {
    $signIn = viaProvider($this, $provider, 'sub-'.Str::random(8), name: 'Jan Hájek');
    $signIn->assertCreated()->assertJsonPath('registered', true)->assertJsonPath('missing', ['phone']);
    ApiContract::matches($signIn, 'POST', '/auth/{method}');
    $token = $signIn->json('token');

    $this->withToken($token)->getJson('/api/me')
        ->assertJsonPath('missing', ['phone'])->assertJsonPath('name', 'Jan Hájek')->assertJsonPath('companies.0.role', 'owner');

    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $link = $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone)]);
    $link->assertNoContent();
    ApiContract::matches($link, 'POST', '/me/identities/{method}');

    $this->withToken($token)->getJson('/api/me')->assertJsonPath('missing', []);
    // Doplněným telefonem se přihlásí tentýž uživatel.
    $this->travel(2)->minutes();
    SignIns::phone($this, $phone, consents: [])->assertOk()->assertJsonPath('user_id', $signIn->json('user_id'));
})->with(['apple', 'google']);

it('stejný účet poskytovatele se příště přihlásí bez souhlasů jako tentýž uživatel', function () {
    $first = viaProvider($this, 'google', 'google-123')->assertCreated();

    viaProvider($this, 'google', 'google-123', consents: [])
        ->assertOk()->assertJsonPath('registered', false)->assertJsonPath('user_id', $first->json('user_id'));
    // Stejné `sub` u jiného poskytovatele je jiná identita.
    viaProvider($this, 'apple', 'google-123')->assertCreated();
});

it('bez obou souhlasů registrace přes poskytovatele neskončí a nonce platí dál', function () {
    $nonce = serverNonce($this);
    $idToken = IdentityTokens::for('apple', 'apple-1', $nonce);

    providerRequest($this, 'apple', $idToken, $nonce, ['ai_assistant'])->assertStatus(422)->assertJsonPath('code', 'consents_required');
    providerRequest($this, 'apple', $idToken, $nonce)->assertCreated();
});

it('tentýž ID token podruhé neprojde', function (string $provider) {
    $nonce = serverNonce($this);
    $idToken = IdentityTokens::for($provider, 'replay-'.$provider, $nonce);

    providerRequest($this, $provider, $idToken, $nonce)->assertCreated();
    providerRequest($this, $provider, $idToken, $nonce, [])->assertStatus(422)->assertJsonPath('code', 'invalid_nonce')
        ->assertJsonPath('message', 'Přihlášení vypršelo nebo už bylo použité, zkus to znovu.');
})->with(['apple', 'google']);

it('ID token s cizím nebo chybějícím nonce neprojde', function (bool $missing) {
    $nonce = serverNonce($this);
    $idToken = IdentityTokens::for('google', 'nonce-sub', $nonce, ['nonce' => $missing ? null : serverNonce($this)]);

    providerRequest($this, 'google', $idToken, $nonce)->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
})->with([
    'nonce jiného přihlášení' => [false],
    'bez nonce' => [true],
]);

it('ID token s čitelným nonce místo jeho otisku neprojde', function (string $provider) {
    $nonce = serverNonce($this);

    providerRequest($this, $provider, IdentityTokens::for($provider, 'plain-nonce', $nonce, ['nonce' => $nonce]), $nonce)
        ->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
})->with(['apple', 'google']);

it('nonce, který server nevydal nebo vypršel, neprojde', function (bool $expired) {
    $nonce = $expired ? serverNonce($this) : 'nevydany-nonce';
    $this->travel($expired ? 11 : 0)->minutes();

    providerRequest($this, 'google', IdentityTokens::for('google', 'sub', $nonce, ['exp' => now()->addMinutes(10)->timestamp]), $nonce)
        ->assertStatus(422)->assertJsonPath('code', 'invalid_nonce');
})->with(['nevydaný' => [false], 'vypršelý' => [true]]);

it('neověřený token odmítne', function (array $claims, bool $foreignKey) {
    $nonce = serverNonce($this);

    providerRequest($this, 'apple', IdentityTokens::for('apple', $claims['sub'] ?? 'a', $nonce, $claims, $foreignKey), $nonce)
        ->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
})->with([
    'cizí příjemce' => [['aud' => 'cz.nekdo.jiny'], false],
    'cizí vydavatel' => [['iss' => 'https://accounts.google.com'], false],
    'prošlý' => [['exp' => 1], false],
    'cizí klíč' => [[], true],
    'bez sub' => [['sub' => ''], false],
]);

it('nesmyslný token odmítne', function () {
    providerRequest($this, 'apple', 'abc.def.ghi', serverNonce($this))->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
});

it('po výměně klíčů u poskytovatele stáhne klíče znovu, nejvýš jednou za minutu', function () {
    Cache::flush();
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([IdentityTokens::googleKeysUrl() => Http::sequence()
        ->push(IdentityTokens::keySet('old-key'))
        ->push(IdentityTokens::keySet('new-key'))
        ->push(IdentityTokens::keySet('newest-key'))]);
    $first = serverNonce($this);
    providerRequest($this, 'google', IdentityTokens::for('google', 'rotation', $first, keyId: 'old-key'), $first)->assertCreated();

    $second = serverNonce($this);
    providerRequest($this, 'google', IdentityTokens::for('google', 'rotation', $second, keyId: 'new-key'), $second, [])->assertOk();

    // Další neznámý klíč do minuty klíče znovu nestahuje.
    $third = serverNonce($this);
    providerRequest($this, 'google', IdentityTokens::for('google', 'rotation', $third, keyId: 'newest-key'), $third, [])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
    Http::assertSentCount(2);
});

it('bez nastaveného ID aplikace přihlášení přes poskytovatele neprojde', function () {
    config(['services.google.client_ids' => []]);

    viaProvider($this, 'google', 'x')->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
});

it('neznámý způsob přihlášení neexistuje', function () {
    $this->postJson('/api/auth/facebook', ['id_token' => 'x'])->assertNotFound();
});

it('telefon jiného uživatele si doplnit nejde', function () {
    $phone = SignIns::freshPhone();
    SignIns::newUser($this, $phone);
    $token = viaProvider($this, 'apple', 'apple-2')->json('token');
    $this->travel(2)->minutes();

    SignIns::requestCode($this, $phone)->assertStatus(202);
    $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone)])
        ->assertStatus(409)->assertJsonPath('code', 'identity_taken');
    $this->withToken($token)->getJson('/api/me')->assertJsonPath('missing', ['phone']);
});

it('špatný kód při doplnění telefonu se počítá do zámku', function () {
    $token = viaProvider($this, 'apple', 'apple-3')->json('token');
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $wrong = SignIns::lastCode($phone) === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $_) {
        $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => $wrong])->assertStatus(422);
    }
    $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => $wrong])->assertStatus(429)->assertJsonPath('code', 'locked');
});

it('údaje přihlášení validuje modul způsobu přihlášení', function () {
    $this->postJson('/api/auth/apple', ['device' => SignIns::device(), ...SignIns::acceptance()])
        ->assertStatus(422)->assertJsonValidationErrors(['id_token', 'nonce']);
    $this->postJson('/api/auth/phone', ['device' => SignIns::device()])
        ->assertStatus(422)->assertJsonValidationErrors(['phone', 'code']);
});
