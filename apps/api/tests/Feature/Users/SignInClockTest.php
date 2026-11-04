<?php

use App\Domain\Users\Methods\Phone\CodeLocks;
use App\Domain\Users\Methods\Phone\LockKey;
use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\TickingClock;
use Tests\Support\Users\SignIns;

afterEach(fn () => TickingClock::reset());

/** @return array{CarbonImmutable, string, SignInOrigin, PhoneCodes, stdClass, CarbonImmutable} */
function clockedSmsFixture(): array
{
    $base = CarbonImmutable::parse('2026-11-04 09:00:00');
    $phone = SignIns::freshPhone();
    $origin = new SignInOrigin('192.0.2.9');
    $codes = app(PhoneCodes::class);
    TickingClock::mutable($base);
    $codes->send($phone, $origin);
    TickingClock::reset();
    $row = DB::table('sign_in_codes')->sole();

    // Další volání projde stejnou cestou a má stejný okamžik rozhodnutí.
    return [$base, $phone, $origin, $codes, $row, CarbonImmutable::parse($row->sent_at)];
}

it('platnost SMS kódu i denní okno začínají okamžikem odeslání', function () {
    $phone = SignIns::freshPhone();
    TickingClock::mutable(CarbonImmutable::parse('2026-11-04 09:00:00'));
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $row = DB::table('sign_in_codes')->sole();
    $sent = Carbon::parse($row->sent_at);
    expect($sent->diffInSeconds(Carbon::parse($row->expires_at), false))->toBe((float) config('sign_in.code.valid_seconds'))
        ->and(Carbon::parse($row->sent_window_start)->equalTo($sent))->toBeTrue()
        ->and(Carbon::parse($row->updated_at)->equalTo($sent))->toBeTrue();
});

it('platnost nonce se počítá od okamžiku vytvoření', function () {
    TickingClock::mutable(CarbonImmutable::parse('2026-11-04 09:00:00'));
    $this->postJson('/api/auth/nonce')->assertCreated();
    $row = DB::table('sign_in_nonces')->sole();
    expect(Carbon::parse($row->created_at)->diffInSeconds(Carbon::parse($row->expires_at), false))
        ->toBe((float) config('sign_in.nonce_seconds'));
});

it('všechna okna a zámky jednoho chybného pokusu mají společný počátek', function () {
    config(['sign_in.lock.attempts' => 1, 'sign_in.lock.phone_attempts' => 1]);
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $wrong = SignIns::lastCode($phone) === '000000' ? '111111' : '000000';
    TickingClock::mutable(CarbonImmutable::parse('2026-11-04 09:00:00'));
    SignIns::withCode($this, $phone, $wrong)->assertStatus(429);
    $rows = DB::table('sign_in_locks')->where('failed_attempts', '>', 0)->get();
    expect($rows->count())->toBeGreaterThanOrEqual(2);
    $start = Carbon::parse($rows->first()->window_start);
    foreach ($rows as $row) {
        expect(Carbon::parse($row->window_start)->equalTo($start))->toBeTrue()
            ->and($start->diffInSeconds(Carbon::parse($row->locked_until), false))->toBe((float) config('sign_in.lock.seconds'))
            ->and(Carbon::parse($row->updated_at)->equalTo($start))->toBeTrue();
    }
});

it('neobnoví denní okno, které skončí až po okamžiku rozhodnutí', function () {
    [$base, $phone, $origin, $codes, $first, $decision] = clockedSmsFixture();
    $window = $decision->addSecond()->subDay();
    DB::table('sign_in_codes')->where('id', $first->id)->update(['sent_at' => null, 'sent_window_start' => $window, 'sent_count' => 1]);
    TickingClock::mutable($base);
    $codes->send($phone, $origin);
    TickingClock::reset();
    $row = DB::table('sign_in_codes')->sole();
    expect((int) $row->sent_count)->toBe(2)
        ->and(CarbonImmutable::parse($row->sent_at)->equalTo($decision))->toBeTrue()
        ->and(CarbonImmutable::parse($row->sent_window_start)->equalTo($window))->toBeTrue();
});

it('nepovolí nové SMS dřív, než v okamžiku rozhodnutí skončí odstup', function () {
    [$base, $phone, $origin, $codes, $first, $decision] = clockedSmsFixture();
    $sent = $decision->addSecond()->subSeconds((int) config('sign_in.code.resend_seconds'));
    DB::table('sign_in_codes')->where('id', $first->id)->update(['sent_at' => $sent]);
    TickingClock::mutable($base);
    expect(fn () => $codes->send($phone, $origin))->toThrow(SignInRejected::class, 'Nový kód půjde poslat za chvíli.');
});

it('staré okno zámku neobnoví, pokud skončí až po okamžiku chybného pokusu', function () {
    $base = CarbonImmutable::parse('2026-11-04 09:00:00');
    $key = new LockKey(str_repeat('a', 64), 10, 100, 900, true, false);
    $locks = app(CodeLocks::class);
    DB::transaction(function () use ($base, $key, $locks) {
        $acquired = $locks->acquire([$key]);
        $window = $base->addSeconds(2)->subSeconds($key->windowSeconds);
        DB::table('sign_in_locks')->where('id', $acquired[0][1]->id)->update(['window_start' => $window, 'failed_attempts' => 1]);
        $acquired = $locks->acquire([$key]);
        TickingClock::mutable($base);
        $locks->fail($acquired);
        TickingClock::reset();
        $row = DB::table('sign_in_locks')->where('id', $acquired[0][1]->id)->sole();
        expect((int) $row->failed_attempts)->toBe(2)
            ->and(CarbonImmutable::parse($row->window_start)->equalTo($window))->toBeTrue()
            ->and(CarbonImmutable::parse($row->updated_at)->equalTo($base->addSecond()))->toBeTrue();
    });
});

it('zbývající čas denního limitu určí k okamžiku rozhodnutí', function () {
    [$base, $phone, $origin, $codes, $first, $decision] = clockedSmsFixture();
    $window = $decision->addSecond()->subDay();
    DB::table('sign_in_codes')->where('id', $first->id)->update([
        'sent_at' => null, 'sent_window_start' => $window, 'sent_count' => config('sign_in.limits.codes_per_phone_per_day'),
    ]);
    TickingClock::mutable($base);
    try {
        $codes->send($phone, $origin);
        test()->fail('Denní limit měl žádost odmítnout.');
    } catch (SignInRejected $error) {
        expect($error->reasonCode)->toBe('daily_limit')->and($error->retryAfter)->toBe(1);
    }
});
