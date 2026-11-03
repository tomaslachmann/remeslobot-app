<?php

use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\TouchAccessToken;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/** Pokus o přihlášení kódem z dané adresy (a volitelně zařízení). */
function attemptFrom(TestCase $test, string $ip, string $phone, string $code, ?array $device = null): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/phone', [
        'phone' => $phone, 'code' => $code, 'device' => $device ?? SignIns::device(), 'consents' => SignIns::CONSENTS,
    ]);
}

function wrongCode(string $phone): string
{
    return SignIns::lastCode($phone) === '000000' ? '111111' : '000000';
}

it('pět špatných kódů zamkne číslo jen pro adresu útočníka', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $wrong = wrongCode($phone);

    foreach (range(1, 4) as $_) {
        attemptFrom($this, '198.51.100.7', $phone, $wrong)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }
    attemptFrom($this, '198.51.100.7', $phone, $wrong)->assertStatus(429)->assertJsonPath('code', 'locked')->assertHeader('Retry-After', '900');
    attemptFrom($this, '198.51.100.7', $phone, SignIns::lastCode($phone))->assertStatus(429)->assertJsonPath('code', 'locked');

    // Majitel čísla z jiné adresy se přihlásí stejným kódem.
    attemptFrom($this, '192.0.2.10', $phone, SignIns::lastCode($phone))->assertCreated();
});

it('zámek platí i pro zařízení, když útočník mění adresy', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $wrong = wrongCode($phone);
    $device = SignIns::device();

    foreach (range(1, 4) as $i) {
        attemptFrom($this, "198.51.100.{$i}", $phone, $wrong, $device)->assertStatus(422);
    }
    attemptFrom($this, '198.51.100.50', $phone, $wrong, $device)->assertStatus(429)->assertJsonPath('code', 'locked');
    attemptFrom($this, '198.51.100.51', $phone, SignIns::lastCode($phone), $device)->assertStatus(429);
    attemptFrom($this, '198.51.100.52', $phone, SignIns::lastCode($phone))->assertCreated();
});

it('dvacet špatných kódů za hodinu ze všech adres zamkne číslo pro všechny', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $wrong = wrongCode($phone);

    foreach (range(1, 19) as $i) {
        attemptFrom($this, '198.51.100.'.intdiv($i, 4), $phone, $wrong)->assertStatus(422);
    }
    attemptFrom($this, '198.51.100.99', $phone, $wrong)->assertStatus(429)->assertJsonPath('code', 'locked');
    attemptFrom($this, '192.0.2.10', $phone, SignIns::lastCode($phone))->assertStatus(429)->assertJsonPath('code', 'locked');
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/api/auth/phone/code', ['phone' => $phone])->assertStatus(429);

    // Po zámku je poslaný kód neplatný; po 15 minutách projde nový.
    $this->travel(16)->minutes();
    attemptFrom($this, '192.0.2.10', $phone, SignIns::lastCode($phone))->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/api/auth/phone/code', ['phone' => $phone])->assertStatus(202);
    attemptFrom($this, '192.0.2.10', $phone, SignIns::lastCode($phone))->assertCreated();
});

it('token vyprší po 90 dnech nečinnosti a každé použití ho prodlouží', function () {
    $token = SignIns::newUser($this);
    $userId = (string) app(AccessTokens::class)->userId($token);

    $this->travel(89)->days();
    $this->withToken($token)->getJson('/api/me')->assertOk();
    $this->travel(89)->days();
    $this->withToken($token)->getJson('/api/me')->assertOk();
    expect(UserContext::run($userId, fn () => DB::table('access_tokens')->value('last_used_at')))->toStartWith(now()->toDateString());

    $this->travel(91)->days();
    $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
});

it('použití tokenu se zapíše nejvýš jednou za hodinu', function () {
    $token = SignIns::newUser($this);
    $userId = (string) app(AccessTokens::class)->userId($token);
    $touches = fn () => UserContext::run($userId, fn () => DB::table('user_action_invocations')->where('command_type', TouchAccessToken::class)->count());

    $this->travel(2)->hours();
    $this->withToken($token)->getJson('/api/me')->assertOk();
    $this->withToken($token)->getJson('/api/me')->assertOk();

    expect($touches())->toBe(1);
});
