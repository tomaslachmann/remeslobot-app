<?php

use App\Support\Tenancy\UserContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\Users\IdentityTokens;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/**
 * Tělo registrace telefonem s čerstvým kódem z SMS, jak ho pošle mobil.
 *
 * @return array<string, mixed>
 */
function phoneRegistration(TestCase $test, ?string $phone = null): array
{
    $phone ??= SignIns::freshPhone();
    SignIns::requestCode($test, $phone)->assertStatus(202);

    return ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(), ...SignIns::acceptance()];
}

/**
 * E-maily, které vidí přihlášený uživatel odpovědi (pod jeho RLS).
 *
 * @param  TestResponse<Response>  $signedIn
 * @return list<string>
 */
function ownEmails(TestResponse $signedIn): array
{
    return UserContext::run((string) $signedIn->json('user_id'), fn () => DB::table('user_emails')->pluck('email')->all());
}

/** ID účtu s tímto číslem, nebo `null`; hledá ho stejná funkce jako přihlášení, tedy na témže spojení. */
function accountWithPhone(mixed $phone): ?string
{
    return DB::scalar('select public.find_user_id_by_phone(?)', [$phone]);
}

it('registrace telefonem uloží e-mail v jednom zápisu', function () {
    $registered = $this->postJson('/api/auth/phone', [...phoneRegistration($this), 'email' => '  Jan.Hajek@Example.CZ '])->assertCreated();
    ApiContract::matches($registered, 'POST', '/auth/{method}');

    expect(ownEmails($registered))->toBe(['jan.hajek@example.cz']);
});

it('bez e-mailu registrace telefonem neprojde a nic nezaloží; s e-mailem pak projde stejným kódem', function (array $email) {
    $body = phoneRegistration($this);

    $rejected = $this->postJson('/api/auth/phone', [...Arr::except($body, 'email'), ...$email])
        ->assertStatus(422)->assertJsonPath('code', 'email_required')->assertJsonPath('message', 'K registraci je potřeba e-mail.');
    ApiContract::matches($rejected, 'POST', '/auth/{method}');
    expect(accountWithPhone($body['phone']))->toBeNull();

    $this->postJson('/api/auth/phone', $body)->assertCreated();
    expect(accountWithPhone($body['phone']))->not->toBeNull();
})->with(['chybí' => [[]], 'je null' => [['email' => null]], 'je prázdný' => [['email' => '   ']]]);

it('neplatný e-mail registraci odmítne s důvodem a nic nezaloží', function (string $email) {
    $body = phoneRegistration($this);

    $rejected = $this->postJson('/api/auth/phone', [...$body, 'email' => $email])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_email')->assertJsonPath('message', 'Tohle není platná e-mailová adresa.');
    ApiContract::matches($rejected, 'POST', '/auth/{method}');
    expect(accountWithPhone($body['phone']))->toBeNull();
})->with(['jan.hajek', 'jan@', 'jan@hajek', 'jan hajek@example.cz']);

it('e-mail se posoudí před souhlasy: neplatný se odmítne hned, platný pokračuje na souhlasy', function () {
    $body = Arr::only(phoneRegistration($this), ['phone', 'code', 'device']);

    $this->postJson('/api/auth/phone', [...$body, 'email' => 'jan@'])->assertStatus(422)->assertJsonPath('code', 'invalid_email');
    $this->postJson('/api/auth/phone', [...$body, 'email' => 'jan@example.cz'])->assertStatus(422)->assertJsonPath('code', 'consents_required');
    $this->postJson('/api/auth/phone', $body)->assertStatus(422)->assertJsonPath('code', 'consents_required');
});

it('se špatným kódem z SMS se e-mail neposuzuje', function () {
    $body = phoneRegistration($this);
    $wrong = $body['code'] === '000000' ? '111111' : '000000';

    $this->postJson('/api/auth/phone', [...$body, 'code' => $wrong, 'email' => 'jan@'])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
});

it('přihlášení existujícího účtu e-mail nežádá a uložený nezmění', function (array $email) {
    $phone = SignIns::freshPhone();
    $registered = $this->postJson('/api/auth/phone', [...phoneRegistration($this, $phone), 'email' => 'prvni@example.cz'])->assertCreated();
    $this->travel(2)->minutes();

    $this->postJson('/api/auth/phone', [...Arr::except(phoneRegistration($this, $phone), 'email'), ...$email])->assertOk();
    expect(ownEmails($registered))->toBe(['prvni@example.cz']);
})->with(['bez e-mailu' => [[]], 'jiný e-mail' => [['email' => 'druhy@example.cz']], 'neplatný e-mail' => [['email' => 'jan@']]]);

it('stejný e-mail smí mít dva účty a každý vidí jen svůj', function () {
    $first = $this->postJson('/api/auth/phone', [...phoneRegistration($this), 'email' => 'dilna@example.cz'])->assertCreated();
    $second = $this->postJson('/api/auth/phone', [...phoneRegistration($this), 'email' => 'dilna@example.cz'])->assertCreated();

    expect($second->json('user_id'))->not->toBe($first->json('user_id'))
        ->and(ownEmails($first))->toBe(['dilna@example.cz'])
        ->and(ownEmails($second))->toBe(['dilna@example.cz'])
        ->and(DB::table('user_emails')->count())->toBe(0);
});

it('registrace přes Apple a Google e-mail nežádá', function (string $provider) {
    IdentityTokens::fake();
    $nonce = (string) $this->postJson('/api/auth/nonce')->assertCreated()->json('nonce');
    $acceptance = Arr::except(SignIns::acceptance(), 'email');

    $registered = $this->postJson("/api/auth/{$provider}", [
        'id_token' => IdentityTokens::for($provider, 'sub-'.Str::random(8), $nonce, []), 'nonce' => $nonce, 'device' => SignIns::device(), ...$acceptance,
    ])->assertCreated();

    expect(ownEmails($registered))->toBe([]);
})->with(['apple', 'google']);
