<?php

use App\Domain\Users\Methods\SignInMethods;
use App\Domain\Users\Platform;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CheckConstraints;
use Tests\Support\Users\SignIns;

it('CHECK druhů identity zná všechny způsoby přihlášení a CHECK platformy enum Platform', function () {
    expect(CheckConstraints::values('user_identities_kind_check'))->toContain(...app(SignInMethods::class)->names())
        ->and(CheckConstraints::values('devices_platform_check'))->toEqualCanonicalizing(array_column(Platform::cases(), 'value'));
});

it('retence smaže staré kódy, zámky a nonce, platný zámek nechá', function () {
    foreach (['old' => now()->subDays(2), 'fresh' => now()] as $label => $at) {
        DB::table('sign_in_codes')->insert(['id' => (string) Str::uuid7(), 'address_hash' => hash('sha256', $label), 'created_at' => $at, 'updated_at' => $at]);
        DB::table('sign_in_nonces')->insert(['id' => (string) Str::uuid7(), 'nonce_hash' => hash('sha256', $label), 'expires_at' => $at, 'created_at' => $at]);
    }
    foreach (['old-lock' => null, 'live-lock' => now()->addMinutes(5)] as $label => $until) {
        DB::table('sign_in_locks')->insert([
            'id' => (string) Str::uuid7(), 'key_hash' => hash('sha256', $label), 'locked_until' => $until,
            'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
    }

    $this->artisan('sign-in:prune')->assertSuccessful();

    expect(DB::table('sign_in_codes')->pluck('address_hash')->all())->toBe([hash('sha256', 'fresh')])
        ->and(DB::table('sign_in_locks')->pluck('key_hash')->all())->toBe([hash('sha256', 'live-lock')])
        ->and(DB::table('sign_in_nonces')->pluck('nonce_hash')->all())->toBe([hash('sha256', 'fresh')]);
});

it('odeslaný kód se započítá do denního počtu čísla', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    expect(DB::table('sign_in_codes')->value('sent_count'))->toBe(1);
});
