<?php

use App\Domain\Users\Methods\Apple\AppleTokens;
use App\Domain\Users\Methods\Apple\KeepAppleToken;
use App\Support\Tenancy\Connections;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Users\IdentityTokens;
use Tests\Support\Users\SignIns;

/*
 * Zrušení přihlášení u Applu při výmazu účtu (#1627), Apple je falešný (`Http::fake`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přihlášení s kódem od Applu | kód se vymění, token se uloží zašifrovaný; další přihlášení ho nahradí |
 * | přihlášení bez kódu, server bez klíče, Apple kód odmítl nebo neodpověděl | přihlášení projde, token není |
 * | server bez klíče | navíc kritický záznam pro provoz |
 * | Apple odmítl náš klíč (`invalid_client`) nebo neodpověděl | ohlásí se a výměna se zkusí znovu, nejvýš třikrát |
 * | odmítnuté přihlášení nového i existujícího uživatele | kód se nevymění |
 * | výmaz účtu | po výmazu se přihlášení u Applu zruší a token zmizí |
 * | Apple neodpovídá | účet je smazaný, zkouší se každou hodinu, za den se vzdá a ohlásí |
 * | účet bez tokenu | Apple se nevolá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    IdentityTokens::fake();
    config(['files.root' => sys_get_temp_dir().'/apple-token-'.Str::uuid7()]);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    $this->publicKey = openssl_pkey_get_details($key)['key'];
    config(['services.apple.team_id' => 'TEAM123456', 'services.apple.key_id' => 'KEY1234567', 'services.apple.private_key' => base64_encode($pem)]);
    $this->owner = DB::connection(Connections::OWNER);
    // Odpovědi Applu: test je smí během běhu změnit.
    $this->apple = (object) ['token' => [['refresh_token' => 'r-1'], 200], 'revoke' => ['', 200]];
    Http::fake([
        AppleTokens::TOKEN_URL => fn () => Http::response(...$this->apple->token),
        AppleTokens::REVOKE_URL => fn () => Http::response(...$this->apple->revoke),
    ]);
    // Přihlášení přes Apple s kódem `$code`; vrátí odpověď.
    $this->signIn = function (?string $code = 'code-1', array $consents = SignIns::CONSENTS, ?array $device = null) {
        $nonce = (string) $this->postJson('/api/auth/nonce')->assertCreated()->json('nonce');

        return $this->postJson('/api/auth/apple', [
            'id_token' => IdentityTokens::for('apple', 'apple-sub', $nonce), 'nonce' => $nonce, 'device' => $device ?? SignIns::device(),
            ...SignIns::acceptance($consents), ...($code === null ? [] : ['authorization_code' => $code]),
        ]);
    };
    $this->calls = fn (string $url): array => Http::recorded(fn (Request $request) => $request->url() === $url)
        ->map(fn (array $pair) => $pair[0]->data())->values()->all();
    $this->erase = function (string $userId): void {
        $this->owner->table('account_deletions')->insert(['user_id' => $userId, 'requested_at' => now()->subDays(30), 'erase_at' => now()->subMinute()]);
    };
    $this->waiting = fn (): int => $this->owner->table('account_erasure_follow_ups')->count();
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

it('přihlášení vymění kód za token a uloží ho zašifrovaný, další přihlášení ho nahradí', function () {
    $userId = ($this->signIn)()->assertCreated()->json('user_id');

    [$exchange] = ($this->calls)(AppleTokens::TOKEN_URL);
    expect(array_diff_key($exchange, ['client_secret' => null]))
        ->toBe(['client_id' => IdentityTokens::APPLE_CLIENT, 'code' => 'code-1', 'grant_type' => 'authorization_code']);
    $headers = new stdClass;
    $claims = (array) JWT::decode($exchange['client_secret'], new Key($this->publicKey, 'ES256'), $headers);
    expect($headers->kid)->toBe('KEY1234567')
        ->and($claims)->toMatchArray(['iss' => 'TEAM123456', 'aud' => 'https://appleid.apple.com', 'sub' => IdentityTokens::APPLE_CLIENT]);

    $stored = $this->owner->table('apple_sign_in_tokens')->sole();
    expect($stored->user_id)->toBe($userId)->and($stored->sealed)->not->toContain('r-1')
        ->and($this->owner->table('user_action_invocations')->whereRaw("input::text like '%r-1%' or input::text like '%code-1%'")->exists())->toBeFalse();

    $this->apple->token = [['refresh_token' => 'r-2'], 200];
    ($this->signIn)('code-2', [])->assertOk();
    ($this->erase)($userId);
    $this->artisan('accounts:erase')->assertSuccessful();
    expect(array_column(($this->calls)(AppleTokens::REVOKE_URL), 'token'))->toBe(['r-2']);
});

it('přihlášení na výměně kódu nezávisí', function (Closure $arrange, ?string $code, int $exchanges, int $reported, int $alerts) {
    Exceptions::fake();
    Log::spy();
    $arrange($this->apple);

    $userId = ($this->signIn)($code)->assertCreated()->json('user_id');

    expect(($this->calls)(AppleTokens::TOKEN_URL))->toHaveCount($exchanges)
        ->and($this->owner->table('apple_sign_in_tokens')->count())->toBe(0);
    Exceptions::assertReportedCount($reported);
    $alerts === 0 ? Log::shouldNotHaveReceived('critical') : Log::shouldHaveReceived('critical')->times($alerts);
    ($this->erase)($userId);
    $this->artisan('accounts:erase')->assertSuccessful();
    expect(($this->calls)(AppleTokens::REVOKE_URL))->toBe([]);
})->with([
    'starší aplikace bez kódu' => [fn () => null, null, 0, 0, 0],
    'server bez klíče' => [fn () => config(['services.apple.private_key' => null]), 'code-1', 0, 0, 1],
    'kód vypršel' => [fn (object $apple) => $apple->token = [['error' => 'invalid_grant'], 400], 'code-1', 1, 0, 0],
    'Apple nezná náš klíč' => [fn (object $apple) => $apple->token = [['error' => 'invalid_client'], 400], 'code-1', 1, 1, 0],
    'Apple neodpovídá' => [fn (object $apple) => $apple->token = ['', 503], 'code-1', 1, 1, 0],
]);

it('nepovedenou výměnu zkusí znovu za chvíli, potřetí už ne', function (int $attempt, ?int $delay) {
    Exceptions::fake();
    ($this->signIn)(null)->assertCreated();
    $this->apple->token = ['', 503];
    $job = (new KeepAppleToken('apple-sub', IdentityTokens::APPLE_CLIENT, 'code-1'))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    app()->call([$job, 'handle']);

    $delay === null ? $job->assertNotReleased() : $job->assertReleased($delay);
})->with([[1, 10], [2, 60], [3, null]]);

it('odmítnuté přihlášení kód nevymění', function () {
    ($this->signIn)('code-1', [])->assertStatus(422);
    // Existující uživatel na zařízení, které patří někomu jinému.
    ($this->signIn)(null)->assertCreated();
    SignIns::phone($this, SignIns::freshPhone(), device: $device = SignIns::device())->assertCreated();
    ($this->signIn)('code-2', [], $device)->assertStatus(409);

    expect(($this->calls)(AppleTokens::TOKEN_URL))->toBe([]);
});

it('výmaz účtu zruší přihlášení u Applu a token nikde nezůstane', function () {
    $userId = ($this->signIn)()->json('user_id');
    ($this->erase)($userId);

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 0.')->assertSuccessful();
    $this->artisan('accounts:erase')->assertSuccessful();

    $revoked = ($this->calls)(AppleTokens::REVOKE_URL);
    expect($revoked)->toHaveCount(1)
        ->and(array_diff_key($revoked[0], ['client_secret' => null]))->toBe(['client_id' => IdentityTokens::APPLE_CLIENT, 'token' => 'r-1', 'token_type_hint' => 'refresh_token'])
        ->and($this->owner->table('apple_sign_in_tokens')->count())->toBe(0)
        ->and(($this->waiting)())->toBe(0);
});

it('Apple, který neodpovídá, výmaz nezdrží; do dne se zkouší a pak se to ohlásí', function () {
    $userId = ($this->signIn)()->json('user_id');
    ($this->erase)($userId);
    $this->apple->revoke = [['error' => 'invalid_client'], 400];
    Exceptions::fake();
    Log::spy();

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 1.')->assertFailed();
    expect($this->owner->table('users')->where('id', $userId)->exists())->toBeFalse()->and(($this->waiting)())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $error) => ! str_contains($error->getMessage(), 'r-1'));

    $this->travel(24)->hours();
    $this->artisan('accounts:erase')->assertFailed();
    expect(($this->waiting)())->toBe(0)->and(($this->calls)(AppleTokens::REVOKE_URL))->toHaveCount(2);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context === ['user_id' => $userId, 'kind' => 'apple_token']);
});
