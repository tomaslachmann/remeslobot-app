<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Users\SignIns;

/** Hodiny se při každém přečtení posunou; na konci testu je vždy vrátíme. */
function advancingSignInClock(): void
{
    $tick = Carbon::parse('2026-11-04 09:00:00');
    Carbon::setTestNow(function () use (&$tick) {
        return $tick = $tick->copy()->addSecond();
    });
}

afterEach(fn () => Carbon::setTestNow());

it('platnost SMS kódu i denní okno začínají okamžikem odeslání', function () {
    $phone = SignIns::freshPhone();
    advancingSignInClock();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $row = DB::table('sign_in_codes')->sole();
    $sent = Carbon::parse($row->sent_at);
    expect($sent->diffInSeconds(Carbon::parse($row->expires_at), false))->toBe((float) config('sign_in.code.valid_seconds'))
        ->and(Carbon::parse($row->sent_window_start)->equalTo($sent))->toBeTrue()
        ->and(Carbon::parse($row->updated_at)->equalTo($sent))->toBeTrue();
});

it('platnost nonce se počítá od okamžiku vytvoření', function () {
    advancingSignInClock();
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
    advancingSignInClock();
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
