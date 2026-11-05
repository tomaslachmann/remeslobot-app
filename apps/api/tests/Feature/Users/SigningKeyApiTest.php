<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Companies;
use Tests\Support\Contracts;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SignedMoneyAction;
use Tests\Support\Signatures\DeviceKey;
use Tests\Support\Users\SignIns;

/*
 * Registrace veřejného klíče zařízení přes API (#275): tak, jak ho posílá telefon. Klíč zapisuje jen
 * zařízení samo svým tokenem a jen jednou; odhlášení ho smaže.
 */

/** Klíč pošle telefon spolu s platformou a push tokenem. */
function putSigningKey(mixed $test, string $token, string $device, string $key): TestResponse
{
    return $test->withToken($token)->putJson("/api/devices/{$device}", ['platform' => 'ios', 'push_token' => null, 'signing_public_key' => $key], IdempotencyKey::header());
}

/** @return array{signing_public_key: string|null, key_created_at: string|null} */
function storedSigningKey(string $token, string $device): array
{
    $row = UserContext::run((string) app(AccessTokens::class)->userId($token), fn () => DB::table('devices')->where('id', $device)->first(['signing_public_key', 'key_created_at']));

    return (array) $row;
}

/**
 * Veřejný klíč jiného druhu, než server přijímá.
 *
 * @param  array<string, int|string>  $options
 */
function foreignPublicKey(array $options): string
{
    $details = openssl_pkey_get_details(openssl_pkey_new($options));

    return str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', (string) $details['key']);
}

/** Nekomprimovaný bod platného klíče P-256: značka 0x04 a 64 bajtů souřadnic. */
function pointOf(): string
{
    static $point = null;

    return $point ??= substr((string) base64_decode(DeviceKey::generate()->public), -65);
}

beforeEach(function () {
    $this->device = SignIns::device();
    $this->token = (string) SignIns::phone($this, SignIns::freshPhone(), device: $this->device)->json('token');
    $this->key = DeviceKey::generate($this->device['id']);
});

it('zařízení zaregistruje svůj veřejný klíč a čas jeho vzniku', function () {
    expect(storedSigningKey($this->token, $this->device['id']))->toBe(['signing_public_key' => null, 'key_created_at' => null]);

    $response = putSigningKey($this, $this->token, $this->device['id'], $this->key->public);

    $response->assertOk()->assertExactJson(['id' => $this->device['id']]);
    ApiContract::matches($response, 'PUT', '/devices/{device}');
    $stored = storedSigningKey($this->token, $this->device['id']);
    expect($stored['signing_public_key'])->toBe($this->key->public)
        ->and($stored['key_created_at'])->not->toBeNull();
});

it('klíč jde zapsat jen jednou: tentýž znovu projde, jiný se odmítne a starý platí dál', function () {
    putSigningKey($this, $this->token, $this->device['id'], $this->key->public)->assertOk();

    $same = putSigningKey($this, $this->token, $this->device['id'], $this->key->public);
    $other = putSigningKey($this, $this->token, $this->device['id'], DeviceKey::generate()->public);

    $same->assertOk();
    $other->assertUnprocessable()->assertJsonPath('code', 'signing_key_exists');
    ApiContract::matches($other, 'PUT', '/devices/{device}');
    expect(storedSigningKey($this->token, $this->device['id'])['signing_public_key'])->toBe($this->key->public);
});

it('změna platformy a push tokenu bez klíče klíč nesmaže', function () {
    putSigningKey($this, $this->token, $this->device['id'], $this->key->public)->assertOk();

    $this->withToken($this->token)->putJson("/api/devices/{$this->device['id']}", ['platform' => 'android', 'push_token' => 'fcm-1'], IdempotencyKey::header())->assertOk();

    expect(storedSigningKey($this->token, $this->device['id'])['signing_public_key'])->toBe($this->key->public);
});

it('odmítnutý klíč nic nezapíše, ani push token', function (Closure $key) {
    $response = $this->withToken($this->token)->putJson("/api/devices/{$this->device['id']}", ['platform' => 'ios', 'push_token' => 'apns-nove', 'signing_public_key' => $key()], IdempotencyKey::header());

    $response->assertUnprocessable()->assertJsonPath('code', 'invalid_signing_key');
    ApiContract::matches($response, 'PUT', '/devices/{device}');
    expect(storedSigningKey($this->token, $this->device['id'])['signing_public_key'])->toBeNull()
        ->and(UserContext::run((string) app(AccessTokens::class)->userId($this->token), fn () => DB::table('devices')->where('id', $this->device['id'])->value('push_token')))->toBeNull();
})->with([
    'není to base64' => fn () => 'tohle není klíč!',
    'base64 bez klíče' => fn () => base64_encode('nesmysl'),
    'jiná křivka' => fn () => foreignPublicKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']),
    'RSA' => fn () => foreignPublicKey(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]),
    'komprimovaný bod' => fn () => base64_encode(hex2bin('3039301306072a8648ce3d020106082a8648ce3d030107032200').(ord(pointOf()[64]) % 2 === 0 ? "\x02" : "\x03").substr(pointOf(), 1, 32)),
    'hybridní bod' => fn () => base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').(ord(pointOf()[64]) % 2 === 0 ? "\x06" : "\x07").substr(pointOf(), 1)),
    'explicitní parametry křivky' => fn () => 'MIIBSzCCAQMGByqGSM49AgEwgfcCAQEwLAYHKoZIzj0BAQIhAP////8AAAABAAAAAAAAAAAAAAAA////////////////MFsEIP////8AAAABAAAAAAAAAAAAAAAA///////////////8BCBaxjXYqjqT57PrvVV2mIa8ZR0GsMxTsPY7zjw+J9JgSwMVAMSdNgiG5wSTamZ44ROdJreBn36QBEEEaxfR8uEsQkf4vOblY6RA8ncDfYEt6zOg9KE5RdiYwpZP40Li/hp/m47n60p8D54WK84zV2sxXs7LtkBoN79R9QIhAP////8AAAAA//////////+85vqtpxeehPO5ysL8YyVRAgEBA0IABEEz6RfjgtDdm2eglTjyS3KGihmwJuPAFrQD73bhQvaa+nddC7aiSSu2Es4HfFq+IkH4+MCJoCMOFA3Iym9gzgc=',
    'smetí na konci' => fn () => base64_encode(base64_decode(DeviceKey::generate()->public).'x'),
    'bod mimo křivku' => fn () => base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004').str_repeat("\x01", 64)),
]);

it('klíč se ukládá v jednotném tvaru', function () {
    putSigningKey($this, $this->token, $this->device['id'], chunk_split($this->key->public, 32, "\n"))->assertOk();

    expect(storedSigningKey($this->token, $this->device['id'])['signing_public_key'])->toBe($this->key->public);
});

it('klíč zapisuje jen zařízení samo: token jiného zařízení ani jiného uživatele nestačí', function () {
    $newDevice = (string) Str::uuid7();
    $other = (string) SignIns::phone($this, SignIns::freshPhone())->json('token');

    putSigningKey($this, $this->token, $newDevice, $this->key->public)->assertNotFound();
    putSigningKey($this, $other, $this->device['id'], $this->key->public)->assertNotFound();

    expect(storedSigningKey($this->token, $this->device['id'])['signing_public_key'])->toBeNull()
        ->and(UserContext::run((string) app(AccessTokens::class)->userId($this->token), fn () => DB::table('devices')->where('id', $newDevice)->exists()))->toBeFalse();
});

it('po odhlášení a novém přihlášení dostane totéž zařízení nový klíč a starý neplatí', function () {
    $phone = SignIns::freshPhone();
    $token = (string) SignIns::phone($this, $phone, device: $device = SignIns::device())->json('token');
    $old = DeviceKey::generate($device['id']);
    $new = DeviceKey::generate($device['id']);
    putSigningKey($this, $token, $device['id'], $old->public)->assertOk();
    $this->withToken($token)->deleteJson('/api/auth/token')->assertSuccessful();
    app('auth')->forgetGuards();

    $signedIn = (string) SignIns::phone($this, $phone, consents: [], device: $device)->assertOk()->json('token');

    putSigningKey($this, $signedIn, $device['id'], $new->public)->assertOk();
    expect(storedSigningKey($signedIn, $device['id'])['signing_public_key'])->toBe($new->public);
});

it('vektory pro telefon: klíč v tvaru SPKI z bodu X9.63 ověří podpis v tvaru DER', function () {
    /** @var array{public_key_spki: string, public_key_x963: string, spki_prefix: string, signed_message: string, signature: string} $vector */
    $vector = json_decode(Contracts::read('signatures/device-signature.json'), true, flags: JSON_THROW_ON_ERROR);
    $company = Companies::create('Vektor');
    $user = Proposals::tradesman($company);
    $device = (string) Str::uuid7();

    $registered = app(Actions::class)->run(Actor::user($user), new RegisterSigningKey($device, 'ios', null, $vector['public_key_spki']));
    $tampered = app(Actions::class)->run(Actor::tradesman($company->id, $user), new SignedMoneyAction($vector['signed_message'].' '), signature: $vector['signature']);
    $signed = app(Actions::class)->run(Actor::tradesman($company->id, $user), new SignedMoneyAction($vector['signed_message']), signature: $vector['signature']);

    expect($registered->ok())->toBeTrue()
        ->and(base64_encode(base64_decode($vector['spki_prefix']).base64_decode($vector['public_key_x963'])))->toBe($vector['public_key_spki'])
        ->and($tampered->outcome)->toBe(Outcome::RejectedSignature)
        ->and($signed->outcome)->toBe(Outcome::Ok);
});
