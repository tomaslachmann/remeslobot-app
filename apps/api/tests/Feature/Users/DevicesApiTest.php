<?php

use App\Domain\Actions\Actor;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\SignOutOtherDevice;
use App\Support\Json\CanonicalJson;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Contracts;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Signatures\DeviceKey;
use Tests\Support\Users\SignIns;

/*
 * Zařízení uživatele a odhlášení jiného zařízení (#515): seznam jen vlastních zařízení s posledním
 * použitím; jiné zařízení se odhlašuje jen s podpisem a smaže se i s tokenem a podpisovým klíčem;
 * zařízení, ze kterého požadavek přišel, touto cestou ne.
 */

/** Podepsaná zpráva odhlášení tak, jak ji skládá telefon. */
function signOutMessage(string $userId, string $deviceId, string $signedInAt): string
{
    return CanonicalJson::encode(['action' => 'sign_out_device', 'user_id' => $userId, 'device_id' => $deviceId, 'signed_in_at' => $signedInAt]);
}

/** @param  array<string, mixed>  $body */
function signOutDevice(mixed $test, string $token, string $deviceId, array $body): TestResponse
{
    return $test->withToken($token)->postJson("/api/devices/{$deviceId}/sign-out", $body, IdempotencyKey::header());
}

/** @return array<string, array<string, mixed>> zařízení ze seznamu podle ID */
function listedDevices(mixed $test, string $token): array
{
    return array_column($test->withToken($token)->getJson('/api/devices')->assertOk()->json('devices'), null, 'id');
}

function deviceExists(string $userId, string $deviceId): bool
{
    return UserContext::run($userId, fn () => DB::table('devices')->where('id', $deviceId)->exists());
}

beforeEach(function () {
    $this->phone = $phone = SignIns::freshPhone();
    $this->phoneA = SignIns::device();
    $this->phoneB = SignIns::device('android');
    $this->tokenA = (string) SignIns::phone($this, $phone, device: $this->phoneA)->assertCreated()->json('token');
    $this->tokenB = (string) SignIns::phone($this, $phone, [], $this->phoneB)->assertOk()->json('token');
    $this->userId = (string) app(AccessTokens::class)->userId($this->tokenA);
    $this->key = DeviceKey::generate($this->phoneA['id']);
    $this->withToken($this->tokenA)->putJson("/api/devices/{$this->phoneA['id']}", ['platform' => 'ios', 'push_token' => null, 'signing_public_key' => $this->key->public], IdempotencyKey::header())->assertOk();
    $this->signedSignOut = function (string $deviceId, ?string $signedInAt = null, ?DeviceKey $key = null): array {
        $signedInAt ??= listedDevices($this, $this->tokenA)[$deviceId]['signed_in_at'];

        return ['signed_in_at' => $signedInAt, 'signature' => ($key ?? $this->key)->sign(signOutMessage($this->userId, $deviceId, $signedInAt))];
    };
});

it('vypíše vlastní zařízení s platformou, posledním použitím a příznakem tohoto zařízení', function () {
    SignIns::newUser($this);

    $response = $this->withToken($this->tokenA)->getJson('/api/devices');

    $response->assertOk();
    ApiContract::matches($response, 'GET', '/devices');
    $devices = array_column($response->json('devices'), null, 'id');
    expect(array_keys($devices))->toEqualCanonicalizing([$this->phoneA['id'], $this->phoneB['id']])
        ->and($devices[$this->phoneA['id']])->toMatchArray(['platform' => 'ios', 'current' => true])
        ->and($devices[$this->phoneB['id']])->toMatchArray(['platform' => 'android', 'current' => false])
        ->and($devices[$this->phoneB['id']]['last_used_at'])->toBeString()
        ->and($devices[$this->phoneB['id']]['signed_in_at'])->toBeString();
});

it('odhlásí jiné zařízení s podpisem: zmizí jeho přihlášení, zařízení i podpisový klíč', function () {
    $keyB = DeviceKey::generate($this->phoneB['id']);
    $this->withToken($this->tokenB)->putJson("/api/devices/{$this->phoneB['id']}", ['platform' => 'android', 'push_token' => 'fcm-b', 'signing_public_key' => $keyB->public], IdempotencyKey::header())->assertOk();

    $response = signOutDevice($this, $this->tokenA, $this->phoneB['id'], ($this->signedSignOut)($this->phoneB['id']));

    $response->assertOk()->assertExactJson(['signed_out' => true]);
    ApiContract::matches($response, 'POST', '/devices/{device}/sign-out');
    expect(deviceExists($this->userId, $this->phoneB['id']))->toBeFalse()
        ->and(UserContext::run($this->userId, fn () => DB::table('access_tokens')->where('device_id', $this->phoneB['id'])->count()))->toBe(0);
    $this->withToken($this->tokenB)->getJson('/api/me')->assertUnauthorized();
    $this->withToken($this->tokenA)->getJson('/api/me')->assertOk();
});

it('bez platného podpisu odmítne s důvodem a nic nezmění', function (Closure $body) {
    $response = signOutDevice($this, $this->tokenA, $this->phoneB['id'], $body($this));

    $response->assertUnprocessable()->assertJsonPath('code', 'rejected_signature')->assertJsonPath('message', 'Tohle musíš potvrdit Face ID nebo kódem telefonu.');
    ApiContract::matches($response, 'POST', '/devices/{device}/sign-out');
    expect(deviceExists($this->userId, $this->phoneB['id']))->toBeTrue();
    $this->withToken($this->tokenB)->getJson('/api/me')->assertOk();
})->with([
    'bez podpisu' => fn (mixed $test) => ['signed_in_at' => listedDevices($test, $test->tokenA)[$test->phoneB['id']]['signed_in_at']],
    'klíč, který uživatel nemá' => fn (mixed $test) => ($test->signedSignOut)($test->phoneB['id'], key: DeviceKey::generate()),
    'podpis jiné zprávy' => fn (mixed $test) => [...($test->signedSignOut)($test->phoneB['id']), 'signed_in_at' => '2026-01-01T00:00:00.000000Z'],
]);

it('zařízení, ze kterého požadavek přišel, touto cestou neodhlásí', function () {
    $response = signOutDevice($this, $this->tokenA, $this->phoneA['id'], ($this->signedSignOut)($this->phoneA['id']));

    $response->assertUnprocessable()->assertJsonPath('code', 'current_device');
    ApiContract::matches($response, 'POST', '/devices/{device}/sign-out');
    expect(deviceExists($this->userId, $this->phoneA['id']))->toBeTrue();
});

it('už odhlášené zařízení nic nezmění', function () {
    $body = ($this->signedSignOut)($this->phoneB['id']);
    signOutDevice($this, $this->tokenA, $this->phoneB['id'], $body)->assertOk()->assertExactJson(['signed_out' => true]);

    signOutDevice($this, $this->tokenA, $this->phoneB['id'], $body)->assertOk()->assertExactJson(['signed_out' => false]);
});

it('starý podpis neodhlásí telefon, který se se stejným ID přihlásil znovu', function () {
    $body = ($this->signedSignOut)($this->phoneB['id']);
    signOutDevice($this, $this->tokenA, $this->phoneB['id'], $body)->assertOk();
    $this->travel(1)->seconds();
    $again = (string) SignIns::phone($this, $this->phone, [], $this->phoneB)->assertOk()->json('token');

    signOutDevice($this, $this->tokenA, $this->phoneB['id'], $body)->assertOk()->assertExactJson(['signed_out' => false]);

    $this->withToken($again)->getJson('/api/me')->assertOk();
});

it('nové přihlášení na známém zařízení posune signed_in_at a starý podpis už ho neodhlásí', function () {
    $body = ($this->signedSignOut)($this->phoneB['id']);
    $this->travel(1)->seconds();
    $again = (string) SignIns::phone($this, $this->phone, [], $this->phoneB)->assertOk()->json('token');

    expect(listedDevices($this, $this->tokenA)[$this->phoneB['id']]['signed_in_at'])->not->toBe($body['signed_in_at'])
        ->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    signOutDevice($this, $this->tokenA, $this->phoneB['id'], $body)->assertOk()->assertExactJson(['signed_out' => false]);
    $this->withToken($again)->getJson('/api/me')->assertOk();
});

it('podepsat smí klíč kteréhokoli zařízení uživatele, i odhlašovaného', function () {
    $keyB = DeviceKey::generate($this->phoneB['id']);
    $this->withToken($this->tokenB)->putJson("/api/devices/{$this->phoneB['id']}", ['platform' => 'android', 'push_token' => null, 'signing_public_key' => $keyB->public], IdempotencyKey::header())->assertOk();

    signOutDevice($this, $this->tokenA, $this->phoneB['id'], ($this->signedSignOut)($this->phoneB['id'], key: $keyB))
        ->assertOk()->assertExactJson(['signed_out' => true]);
});

it('podepsaná zpráva odpovídá vektoru pro telefon', function () {
    /** @var array{vectors: list<array{user_id: string, device_id: string, signed_in_at: string, signed_message: string}>} $file */
    $file = json_decode(Contracts::read('signatures/device-sign-out.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($file['vectors'] as $vector) {
        expect(SignOutOtherDevice::direct(strtoupper($vector['device_id']), $vector['signed_in_at'], null)->signedMessage(Actor::user($vector['user_id'])))
            ->toBe($vector['signed_message']);
    }
});

it('cizí zařízení se nedá vypsat ani odhlásit', function () {
    $foreignDevice = SignIns::device();
    $foreign = (string) SignIns::phone($this, SignIns::freshPhone(), device: $foreignDevice)->assertCreated()->json('token');
    $foreignUser = (string) app(AccessTokens::class)->userId($foreign);
    $signedInAt = listedDevices($this, $foreign)[$foreignDevice['id']]['signed_in_at'];

    expect(listedDevices($this, $this->tokenA))->not->toHaveKey($foreignDevice['id']);
    signOutDevice($this, $this->tokenA, $foreignDevice['id'], ($this->signedSignOut)($foreignDevice['id'], $signedInAt))
        ->assertOk()->assertExactJson(['signed_out' => false]);
    expect(deviceExists($foreignUser, $foreignDevice['id']))->toBeTrue();
    $this->withToken($foreign)->getJson('/api/me')->assertOk();
});

it('bez přihlášení nic nevypíše ani neodhlásí', function () {
    $this->withoutToken()->getJson('/api/devices')->assertUnauthorized();
    $this->postJson("/api/devices/{$this->phoneB['id']}/sign-out", ['signed_in_at' => 'x'], IdempotencyKey::header())->assertUnauthorized();
});
