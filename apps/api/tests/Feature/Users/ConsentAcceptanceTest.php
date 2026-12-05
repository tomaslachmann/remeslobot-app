<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\UserInsert;
use Tests\Support\ApiContract;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Přijetí souhlasů při registraci (#177): klient pošle ke každému souhlasu verzi a otisk znění
 * a k nim texty obrazovky registrace; server je porovná s aktuálním zněním a uloží jméno,
 * verzi, otisk, jazyk a čas. Otisky test počítá ze souborů ({@see SignIns::reference()}).
 */

/**
 * Registrace telefonem s přijetím upraveným podle `$change`.
 *
 * @param  Closure(array<string, mixed>): array<string, mixed>  $change
 * @return array{0: TestResponse<Response>, 1: string, 2: string}
 */
function registerAccepting(TestCase $test, Closure $change): array
{
    $phone = SignIns::freshPhone();
    SignIns::requestCode($test, $phone)->assertStatus(202);
    $code = SignIns::lastCode($phone);

    return [$test->postJson('/api/auth/phone', ['phone' => $phone, 'code' => $code, 'device' => SignIns::device(), ...$change(SignIns::acceptance())]), $phone, $code];
}

it('přijetí souhlasu uloží jméno, verzi, otisk a jazyk znění, čas a texty obrazovky registrace', function () {
    $this->freezeSecond();
    $acceptance = SignIns::acceptance();

    [$signIn] = registerAccepting($this, fn (array $given) => $given);

    $signIn->assertCreated();
    ApiContract::matches($signIn, 'POST', '/auth/{method}');
    $hashes = array_column($acceptance['consents'], 'hash', 'name');
    $versions = array_column($acceptance['consents'], 'version', 'name');
    $screen = $acceptance['registration_texts'];
    $rows = UserContext::run($signIn->json('user_id'), fn () => DB::table('user_consents')->orderBy('kind')
        ->get(['kind', 'version', 'content_hash', 'language', 'registration_texts_version', 'registration_texts_hash', 'given_at'])
        ->map(fn (object $row) => (array) $row)->all());

    expect($rows)->toBe(array_map(fn (string $kind) => [
        'kind' => $kind, 'version' => $versions[$kind], 'content_hash' => $hashes[$kind], 'language' => 'cs',
        'registration_texts_version' => $screen['version'], 'registration_texts_hash' => $screen['hash'],
        'given_at' => DB::scalar('select ?::timestamptz::text', [now()->toIso8601String()]),
    ], ['ai_assistant', 'terms']));
});

it('registrace se starou verzí nebo nesedícím otiskem je odmítnutá a kód platí dál', function (Closure $change) {
    [$rejected, $phone, $code] = registerAccepting($this, $change);

    $rejected->assertStatus(422)->assertJsonPath('code', 'consents_outdated')
        ->assertJsonPath('message', 'Znění souhlasů se změnilo. Přečti si nové znění a potvrď ho znovu.');
    ApiContract::matches($rejected, 'POST', '/auth/{method}');
    expect(DB::scalar('select public.find_user_id_by_phone(?)', [PhoneNumbers::normalize($phone)]))->toBeNull();
    SignIns::withCode($this, $phone, $code, SignIns::CONSENTS)->assertCreated();
})->with([
    'stará verze souhlasu' => [fn (array $given) => withConsent($given, 'terms', ['version' => '2026-11'])],
    'otisk jiného znění souhlasu' => [fn (array $given) => withConsent($given, 'ai_assistant', ['hash' => hash('sha256', 'jiné znění')])],
    'stará verze textů registrace' => [fn (array $given) => ['registration_texts' => ['version' => '2026-11-02.1'] + $given['registration_texts']] + $given],
    'otisk jiných textů registrace' => [fn (array $given) => ['registration_texts' => ['hash' => hash('sha256', 'jiné texty')] + $given['registration_texts']] + $given],
]);

it('bez textů obrazovky registrace registrace neskončí', function () {
    [$rejected] = registerAccepting($this, fn (array $given) => array_diff_key($given, ['registration_texts' => true]));

    $rejected->assertStatus(422)->assertJsonPath('code', 'consents_required');
    ApiContract::matches($rejected, 'POST', '/auth/{method}');
});

it('tvar přijetí hlídá validace: souhlas dvakrát, otisk jiného tvaru, bez otisku nebo jako samotné jméno', function (Closure $change, string $field) {
    [$invalid] = registerAccepting($this, $change);

    $invalid->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'souhlas dvakrát' => [fn (array $given) => ['consents' => [...$given['consents'], $given['consents'][0]]] + $given, 'consents.0.name'],
    'otisk velkými písmeny' => [fn (array $given) => withConsent($given, 'terms', ['hash' => strtoupper($given['consents'][0]['hash'])]), 'consents.0.hash'],
    'bez otisku' => [fn (array $given) => withConsent($given, 'terms', ['hash' => null]), 'consents.0.hash'],
    'jen jméno jako dřív' => [fn (array $given) => ['consents' => SignIns::CONSENTS] + $given, 'consents.0'],
    'texty registrace bez verze' => [fn (array $given) => ['registration_texts' => ['hash' => $given['registration_texts']['hash']]] + $given, 'registration_texts.version'],
]);

it('existující uživatel se přihlásí i se starým zněním, souhlasy se posuzují jen při registraci', function () {
    $phone = SignIns::freshPhone();
    SignIns::phone($this, $phone)->assertCreated();
    $this->travel(2)->minutes();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    $this->postJson('/api/auth/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(),
        ...withConsent(SignIns::acceptance(), 'terms', ['version' => '2026-11'])])->assertOk();
});

it('databáze nový souhlas bez otisku, jazyka nebo textů registrace nepřijme', function () {
    $userId = (string) app(AccessTokens::class)->userId(SignIns::newUser($this));

    $insert = fn () => app(Actions::class)->run(Actor::user($userId), new UserInsert('user_consents', [
        'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => 'terms', 'version' => '2026-11-04.1', 'given_at' => now(),
    ]));

    expect($insert)->toThrow(QueryException::class, 'user_consents_text_check');
});

/**
 * Přijetí s pozměněným souhlasem `$name`.
 *
 * @param  array<string, mixed>  $given
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function withConsent(array $given, string $name, array $changes): array
{
    $given['consents'] = array_map(fn (array $consent) => $consent['name'] === $name ? [...$consent, ...$changes] : $consent, $given['consents']);

    return $given;
}
