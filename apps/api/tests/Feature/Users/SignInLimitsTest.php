<?php

use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Users\Codes\Channels\CodeChannels;
use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Database\Transaction;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\ApiContract;
use Tests\Support\Users\SignIns;

it('kód z SMS jde jen na mobilní čísla z povolených regionů', function (string $phone) {
    SignIns::requestCode($this, $phone)->assertStatus(422)->assertJsonPath('code', 'unsupported_phone')
        ->assertJsonPath('message', 'Na toto číslo kód neposíláme; zadej mobilní číslo.');

    expect(app(FakeSmsSender::class)->sent())->toBe([]);
})->with([
    'Svatý Tomáš (SMS pumping)' => ['+239 990 1234'],
    'prémiová linka USA' => ['+1 900 555 0123'],
    'prémiová linka CZ' => ['+420 900 123 456'],
    'pevná linka CZ' => ['+420 212 345 678'],
    'mobil mimo povolené regiony' => ['+44 7400 123456'],
]);

it('povolený region jde rozšířit konfigurací', function () {
    config(['sign_in.sms_regions' => ['CZ', 'SK', 'GB']]);

    SignIns::requestCode($this, '+44 7400 123456')->assertStatus(202);
});

it('na jedno číslo odejde za den jen omezený počet kódů', function () {
    config(['sign_in.limits.codes_per_phone_per_day' => 2]);
    $phone = SignIns::freshPhone();

    SignIns::requestCode($this, $phone)->assertStatus(202);
    $this->travel(61)->seconds();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $this->travel(61)->seconds();
    SignIns::requestCode($this, $phone)->assertStatus(429)->assertJsonPath('code', 'daily_limit');

    $this->travel(1)->days();
    SignIns::requestCode($this, $phone)->assertStatus(202);
});

it('žádosti o kód z jedné IP adresy jsou omezené', function () {
    config(['sign_in.limits.codes_per_ip_per_hour' => 2]);

    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(202);
    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(202);
    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(429);
    // Jiná IP adresa limit nesdílí.
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->postJson('/api/auth/phone/code', ['phone' => SignIns::freshPhone()])->assertStatus(202);
});

it('globální denní strop počítá jen odeslané kódy a jeho vyčerpání ohlásí provozovateli', function () {
    config(['sign_in.limits.codes_per_day' => 2]);
    Log::spy();
    $from = fn (string $ip, string $phone) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/phone/code', ['phone' => $phone]);

    // Neplatné požadavky strop nevyčerpají.
    $from('10.0.0.1', '+420 212 345 678')->assertStatus(422);
    $from('10.0.0.2', 'garbage')->assertStatus(422);
    $from('10.0.0.3', SignIns::freshPhone())->assertStatus(202);
    $from('10.0.0.4', SignIns::freshPhone())->assertStatus(202);
    $limited = $from('10.0.0.5', SignIns::freshPhone());
    $from('10.0.0.6', SignIns::freshPhone())->assertStatus(429);

    $limited->assertStatus(429)->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('message', 'Příliš mnoho požadavků, zkus to později.');
    ApiContract::matches($limited, 'POST', '/auth/phone/code');
    Log::shouldHaveReceived('critical')->once();
});

it('nad database store strop počítá jen kód, který odešel, a provozovatele upozorní jednou za den', function () {
    // Testy běží nad `array`, produkce nad `database`: zápočet jde v transakci volajícího a rollback ho vrátí.
    config(['cache.default' => 'database', 'sign_in.limits.codes_per_day' => 2]);
    app()->forgetInstance(Limiter::class);
    RateLimiter::clearResolvedInstance(Limiter::class);
    Log::spy();
    $send = function (string $phone): ?string {
        try {
            app(PhoneCodes::class)->send($phone, new SignInOrigin('10.0.0.1'));

            return null;
        } catch (SignInRejected $rejected) {
            return $rejected->reasonCode;
        }
    };
    // Zápočet v transakci, která se vrátí, strop nespotřebuje.
    expect(fn () => Transaction::run(function () {
        app(CodeChannels::class)->get('sms')->dailyCap()->take();

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);

    expect([$send('+420777999881'), $send('+420777999882'), $send('+420777999883'), $send('+420777999884')])
        ->toBe([null, null, 'rate_limited', 'rate_limited'])
        ->and(app(FakeSmsSender::class)->sent())->toHaveCount(2)
        ->and(DB::table('sign_in_codes')->whereNotNull('code_hash')->count())->toBe(2);
    Log::shouldHaveReceived('critical')->once();
});

it('adresy z jedné IPv6 sítě /64 sdílí limit', function () {
    config(['sign_in.limits.codes_per_ip_per_hour' => 1]);
    $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/phone/code', ['phone' => SignIns::freshPhone()]);

    $from('2001:db8::1')->assertStatus(202);
    $from('2001:db8::2')->assertStatus(429);
    $from('2001:db8:0:1::1')->assertStatus(202);
});

it('pokusy o přihlášení z jedné IP adresy jsou omezené', function () {
    config(['sign_in.limits.attempts_per_ip_per_minute' => 3]);
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);

    foreach (range(1, 3) as $_) {
        SignIns::withCode($this, $phone, 'x')->assertStatus(422);
    }
    SignIns::withCode($this, $phone, 'x')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    $nonce = $this->postJson('/api/auth/nonce');
    $nonce->assertStatus(429)->assertHeader('Retry-After');
    ApiContract::matches($nonce, 'POST', '/auth/nonce');
});

it('různé zápisy téhož čísla sdílí jeden zámek', function () {
    SignIns::requestCode($this, '+420777555111')->assertStatus(202);
    $wrong = SignIns::lastCode('+420777555111') === '000000' ? '111111' : '000000';

    foreach (['777 555 111', '00420 777 555 111', '+420 777-555-111', '(777) 555 111'] as $notation) {
        SignIns::withCode($this, $notation, $wrong)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }
    SignIns::withCode($this, '+420 777 555 111', $wrong)->assertStatus(429)->assertJsonPath('code', 'locked');
});

it('kód odmítnutý kvůli odstupu globální denní strop nespotřebuje', function () {
    config(['sign_in.limits.codes_per_day' => 2]);
    $phone = SignIns::freshPhone();

    SignIns::requestCode($this, $phone)->assertStatus(202);
    SignIns::requestCode($this, $phone)->assertStatus(429)->assertJsonPath('code', 'too_soon');
    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(202);
});

it('kód poslaný před zámkem čísla pro všechny neplatí ani po jeho skončení', function () {
    config(['sign_in.lock.phone_attempts' => 2, 'sign_in.lock.phone_window_seconds' => 60, 'sign_in.lock.seconds' => 60]);
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $code = SignIns::lastCode($phone);
    $wrong = $code === '000000' ? '111111' : '000000';

    SignIns::withCode($this, $phone, $wrong)->assertStatus(422);
    SignIns::withCode($this, $phone, $wrong)->assertStatus(429)->assertJsonPath('code', 'locked');
    $this->travel(61)->seconds();

    SignIns::withCode($this, $phone, $code, SignIns::CONSENTS)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
});

it('úspěšné přihlášení nevynuluje špatné kódy započtené číslu ze všech adres', function () {
    config(['sign_in.lock.phone_attempts' => 3]);
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $wrong = fn (): string => SignIns::lastCode($phone) === '000000' ? '111111' : '000000';
    foreach (range(1, 2) as $_) {
        SignIns::withCode($this, $phone, $wrong())->assertStatus(422);
    }
    SignIns::withCode($this, $phone, SignIns::lastCode($phone), SignIns::CONSENTS)->assertCreated();

    SignIns::requestCode($this, $phone)->assertStatus(202);
    SignIns::withCode($this, $phone, $wrong())->assertStatus(429)->assertJsonPath('code', 'locked');
});
