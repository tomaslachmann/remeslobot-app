<?php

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

    // Po zámku je poslaný kód neplatný. Po 15 minutách jde poslat nový, ale každý další špatný
    // kód v téže hodině číslo zamkne znovu: pojistka je 20 za hodinu, ne za 15 minut.
    $this->travel(16)->minutes();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/api/auth/phone/code', ['phone' => $phone])->assertStatus(202);
    attemptFrom($this, '198.51.100.200', $phone, wrongCode($phone))->assertStatus(429)->assertJsonPath('code', 'locked');

    // Po skončení hodiny se počítá znovu a majitel se přihlásí.
    $this->travel(61)->minutes();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/api/auth/phone/code', ['phone' => $phone])->assertStatus(202);
    attemptFrom($this, '198.51.100.201', $phone, wrongCode($phone))->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    attemptFrom($this, '192.0.2.10', $phone, SignIns::lastCode($phone))->assertCreated();
});

it('starý překlep se do zámku adresy po uplynutí okna nepočítá', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    foreach (range(1, 4) as $_) {
        attemptFrom($this, '198.51.100.7', $phone, wrongCode($phone))->assertStatus(422);
    }

    $this->travel(20)->hours();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    attemptFrom($this, '198.51.100.7', $phone, wrongCode($phone))->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    attemptFrom($this, '198.51.100.7', $phone, SignIns::lastCode($phone))->assertCreated();
});

it('IPv4 mapované v IPv6 jsou samostatné adresy', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    foreach (range(1, 5) as $_) {
        attemptFrom($this, '::ffff:198.51.100.7', $phone, wrongCode($phone));
    }

    attemptFrom($this, '::ffff:198.51.100.7', $phone, SignIns::lastCode($phone))->assertStatus(429);
    attemptFrom($this, '::ffff:192.0.2.10', $phone, SignIns::lastCode($phone))->assertCreated();
});
