<?php

use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Kontrakt;
use Tests\Support\Users\SignIns;

it('bez tokenu, s cizím nebo zneplatněným tokenem nic neprojde', function (?string $token) {
    $request = $token === null ? $this : $this->withToken($token);

    $request->getJson('/api/me')->assertUnauthorized();
})->with([
    'bez tokenu' => [null],
    'nesmysl' => ['abc'],
    'neexistující' => ['rb_'.Str::random(43)],
]);

it('odhlášení zneplatní token, smaže zařízení i push token a uvolní ho dalšímu uživateli', function () {
    $device = SignIns::device();
    $token = SignIns::phone($this, SignIns::freshPhone(), device: $device)->json('token');
    $userId = (string) app(AccessTokens::class)->userId($token);
    $this->withToken($token)->putJson("/api/devices/{$device['id']}", ['platform' => 'ios', 'push_token' => 'apns-123'])->assertOk();

    $this->withToken($token)->deleteJson('/api/auth/token')->assertNoContent();

    $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    expect(UserContext::run($userId, fn () => [DB::table('devices')->count(), DB::table('access_tokens')->count()]))->toBe([0, 0]);
    // Na stejném telefonu se po odhlášení přihlásí někdo jiný.
    SignIns::phone($this, SignIns::freshPhone(), device: $device)->assertCreated();
});

it('nové přihlášení na stejném zařízení zneplatní starý token', function () {
    $phone = SignIns::freshPhone();
    $device = SignIns::device();
    $old = SignIns::phone($this, $phone, device: $device)->json('token');
    $this->travel(2)->minutes();

    $new = SignIns::phone($this, $phone, consents: [], device: $device)->assertOk()->json('token');

    $this->withToken($old)->getJson('/api/me')->assertUnauthorized();
    $this->withToken($new)->getJson('/api/me')->assertOk();
});

it('na jiném zařízení zůstane starý token platný', function () {
    $phone = SignIns::freshPhone();
    $old = SignIns::phone($this, $phone)->json('token');
    $this->travel(2)->minutes();

    SignIns::phone($this, $phone, consents: [])->assertOk();

    $this->withToken($old)->getJson('/api/me')->assertOk();
});

it('zařízení jiného uživatele si nikdo nepřivlastní', function () {
    $device = SignIns::device();
    $owner = SignIns::phone($this, SignIns::freshPhone(), device: $device)->json('token');
    $other = SignIns::newUser($this);

    SignIns::phone($this, SignIns::freshPhone(), device: $device)->assertStatus(409)->assertJsonPath('code', 'device_taken');
    $this->withToken($other)->putJson("/api/devices/{$device['id']}", ['platform' => 'android', 'push_token' => 'x'])->assertNotFound();

    $this->withToken($owner)->getJson('/api/me')->assertOk();
    expect(ownRows($owner, 'devices', 'platform'))->toBe(['ios'])
        ->and(ownRows($other, 'devices', 'id'))->not->toContain($device['id']);
});

it('zařízení zaregistruje platformu a push token', function () {
    $token = SignIns::newUser($this);
    $id = (string) Str::uuid7();

    $response = $this->withToken($token)->putJson("/api/devices/{$id}", ['platform' => 'android', 'push_token' => 'fcm-1']);

    $response->assertOk()->assertExactJson(['id' => $id]);
    Kontrakt::odpovida($response, 'PUT', '/devices/{device}');
    $this->withToken($token)->putJson("/api/devices/{$id}", ['platform' => 'android', 'push_token' => null])->assertOk();
    expect(UserContext::run((string) app(AccessTokens::class)->userId($token), fn () => DB::table('devices')->where('id', $id)->first(['platform', 'push_token'])))
        ->toEqual((object) ['platform' => 'android', 'push_token' => null]);
});

it('uživatel vidí jen vlastní zařízení, tokeny a souhlasy', function () {
    $first = SignIns::newUser($this);
    $second = SignIns::newUser($this);
    $firstId = app(AccessTokens::class)->userId($first);

    expect(DB::table('devices')->count())->toBe(0)
        ->and(DB::table('access_tokens')->count())->toBe(0);
    UserContext::run($firstId, function () use ($firstId) {
        foreach (['devices', 'access_tokens', 'user_consents', 'user_identities'] as $table) {
            expect(DB::table($table)->pluck('user_id')->unique()->all())->toBe([$firstId]);
        }
        expect(User::query()->find($firstId)?->id)->toBe($firstId);
    });
    expect(ownRows($second, 'devices', 'user_id'))->not->toContain($firstId)->toHaveCount(1);
});

it('server drží jen otisk tokenu', function () {
    $token = SignIns::newUser($this);

    expect(ownRows($token, 'access_tokens', 'token_hash'))->toBe([hash('sha256', $token)]);
});

it('funkce pro token vrátí jen ID uživatele a jen aplikaci', function () {
    $function = DB::selectOne("select pg_get_function_result(p.oid) as result, p.prosecdef, p.proconfig::text as config from pg_proc p where proname = 'find_user_id_by_access_token'");

    expect($function->result)->toBe('uuid')->and($function->prosecdef)->toBeTrue()->and($function->config)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and(DB::scalar("select has_function_privilege('public', 'public.find_user_id_by_access_token(text)', 'EXECUTE')"))->toBeFalse();
});

/**
 * Hodnoty sloupce z uživatelské tabulky, jak je pod RLS vidí vlastník tokenu.
 *
 * @return list<mixed>
 */
function ownRows(string $token, string $table, string $column): array
{
    return UserContext::run((string) app(AccessTokens::class)->userId($token), fn () => DB::table($table)->pluck($column)->all());
}
