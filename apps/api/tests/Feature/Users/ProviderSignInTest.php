<?php

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Kontrakt;
use Tests\Support\Users\IdentityTokens;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

beforeEach(fn () => IdentityTokens::fake());

/**
 * @param  list<string>  $consents
 * @return TestResponse<Response>
 */
function viaProvider(TestCase $test, string $provider, string $idToken, array $consents = SignIns::CONSENTS, ?string $name = null)
{
    return $test->postJson("/api/auth/{$provider}", ['id_token' => $idToken, 'device' => SignIns::device(), 'consents' => $consents, 'name' => $name]);
}

it('po registraci přes poskytovatele chybí jen telefon a jde doplnit kódem z SMS', function (string $provider) {
    $signIn = viaProvider($this, $provider, IdentityTokens::for($provider, 'sub-'.Str::random(8)), name: 'Jan Hájek');
    $signIn->assertCreated()->assertJsonPath('registered', true)->assertJsonPath('missing', ['phone']);
    Kontrakt::odpovida($signIn, 'POST', '/auth/{method}');
    $token = $signIn->json('token');

    $this->withToken($token)->getJson('/api/me')
        ->assertJsonPath('missing', ['phone'])->assertJsonPath('name', 'Jan Hájek')->assertJsonPath('companies.0.role', 'owner');

    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $link = $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone)]);
    $link->assertNoContent();
    Kontrakt::odpovida($link, 'POST', '/me/identities/{method}');

    $this->withToken($token)->getJson('/api/me')->assertJsonPath('missing', []);
    // Doplněným telefonem se přihlásí tentýž uživatel.
    $this->travel(2)->minutes();
    SignIns::phone($this, $phone, consents: [])->assertOk()->assertJsonPath('user_id', $signIn->json('user_id'));
})->with(['apple', 'google']);

it('stejný účet poskytovatele se příště přihlásí bez souhlasů jako tentýž uživatel', function () {
    $first = viaProvider($this, 'google', IdentityTokens::for('google', 'google-123'))->assertCreated();

    viaProvider($this, 'google', IdentityTokens::for('google', 'google-123'), consents: [])
        ->assertOk()->assertJsonPath('registered', false)->assertJsonPath('user_id', $first->json('user_id'));
    // Stejné `sub` u jiného poskytovatele je jiná identita.
    viaProvider($this, 'apple', IdentityTokens::for('apple', 'google-123'))->assertCreated();
});

it('bez obou souhlasů registrace přes poskytovatele neskončí', function () {
    viaProvider($this, 'apple', IdentityTokens::for('apple', 'apple-1'), consents: ['ai_assistant'])
        ->assertStatus(422)->assertJsonPath('code', 'consents_required');
});

it('neověřený token odmítne', function (string $token) {
    viaProvider($this, 'apple', $token)->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
})->with([
    'cizí příjemce' => fn () => IdentityTokens::for('apple', 'a', ['aud' => 'cz.nekdo.jiny']),
    'cizí vydavatel' => fn () => IdentityTokens::for('apple', 'a', ['iss' => 'https://accounts.google.com']),
    'prošlý' => fn () => IdentityTokens::for('apple', 'a', ['exp' => now()->subMinute()->timestamp]),
    'cizí klíč' => fn () => IdentityTokens::for('apple', 'a', foreignKey: true),
    'bez sub' => fn () => IdentityTokens::for('apple', ''),
    'nesmysl' => fn () => 'abc.def.ghi',
]);

it('bez nastaveného ID aplikace přihlášení přes poskytovatele neprojde', function () {
    config(['services.google.client_ids' => []]);

    viaProvider($this, 'google', IdentityTokens::for('google', 'x'))->assertStatus(422)->assertJsonPath('code', 'invalid_identity_token');
});

it('neznámý způsob přihlášení neexistuje', function () {
    viaProvider($this, 'facebook', 'x')->assertNotFound();
});

it('telefon jiného uživatele si doplnit nejde', function () {
    $phone = SignIns::freshPhone();
    SignIns::newUser($this, $phone);
    $token = viaProvider($this, 'apple', IdentityTokens::for('apple', 'apple-2'))->json('token');
    $this->travel(2)->minutes();

    SignIns::requestCode($this, $phone)->assertStatus(202);
    $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone)])
        ->assertStatus(409)->assertJsonPath('code', 'identity_taken');
    $this->withToken($token)->getJson('/api/me')->assertJsonPath('missing', ['phone']);
});

it('špatný kód při doplnění telefonu se počítá do zámku', function () {
    $token = viaProvider($this, 'apple', IdentityTokens::for('apple', 'apple-3'))->json('token');
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $wrong = SignIns::lastCode($phone) === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $_) {
        $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => $wrong])->assertStatus(422);
    }
    $this->withToken($token)->postJson('/api/me/identities/phone', ['phone' => $phone, 'code' => $wrong])->assertStatus(429)->assertJsonPath('code', 'locked');
});

it('bez ID tokenu přihlášení přes poskytovatele odmítne jako neplatné údaje', function () {
    $this->postJson('/api/auth/apple', ['device' => SignIns::device(), 'consents' => SignIns::CONSENTS])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
});
