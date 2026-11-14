<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\RecordAccountNameForms;
use App\Domain\Users\Actions\RenameUser;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Pády jména účtu v Nastavení (#1060, zakladatel 14. 11. 2026: „Navrhne model, opraví v Nastavení“)
 * a rod povinný v registraci („bez rodu se registrace nedokončí“).
 */

function nameFormsBody(array $override = []): array
{
    return ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou', ...$override];
}

function storedShortName(string $userId): ?string
{
    return UserContext::run($userId, fn () => DB::table('users')->where('id', $userId)->value('short_name'));
}

/** Účet s tokenem a jménem; tvary zatím nemá. */
function namedAccount(TestCase $test): array
{
    $token = SignIns::newUser($test);
    $userId = (string) $test->withToken($token)->getJson('/api/me')->json('id');
    app(Actions::class)->run(Actor::user($userId), new RenameUser('Jana Horáková'));

    return [$token, $userId];
}

it('účet bez tvarů je dostane jako null a po opravě je přečte', function () {
    [$token] = namedAccount($this);

    $empty = $this->withToken($token)->getJson('/api/me/name-forms');
    $empty->assertOk()->assertExactJson(['name' => 'Jana Horáková', 'short_name' => null, 'initial' => null, 'name_forms' => null]);
    ApiContract::matches($empty, 'GET', '/me/name-forms');

    $saved = $this->withToken($token)->putJson('/api/me/name-forms', nameFormsBody(), ['Idempotency-Key' => (string) Str::uuid7()]);
    $saved->assertOk()->assertJsonPath('short_name', 'Horáková')->assertJsonPath('initial', 'H')
        ->assertJsonPath('name_forms.genitive', 'Horákové')->assertJsonPath('name_forms.dative', 'Horákové')
        ->assertJsonPath('name_forms.accusative', 'Horákovou')->assertJsonPath('name_forms.instrumental', 'Horákovou');
    ApiContract::matches($saved, 'PUT', '/me/name-forms');
    $this->withToken($token)->getJson('/api/me/name-forms')->assertOk()->assertJsonPath('name_forms.genitive', 'Horákové');
});

it('oprava přepíše návrh modelu', function () {
    [$token, $userId] = namedAccount($this);
    app(Actions::class)->run(Actor::user($userId), new RecordAccountNameForms(nameFormsBody(['short_name' => 'Horák', 'genitive' => 'Horáka']), 'Jana Horáková'));
    expect(storedShortName($userId))->toBe('Horák');

    $this->withToken($token)->putJson('/api/me/name-forms', nameFormsBody(), ['Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    expect(storedShortName($userId))->toBe('Horáková');
});

it('neúplné, moc dlouhé nebo nepoctivé tvary odmítne a nic nezmění', function (array $override, int $status, ?string $code) {
    [$token, $userId] = namedAccount($this);

    $response = $this->withToken($token)->putJson('/api/me/name-forms', nameFormsBody($override), ['Idempotency-Key' => (string) Str::uuid7()]);

    $response->assertStatus($status);
    if ($code !== null) {
        $response->assertJsonPath('code', $code);
    }
    expect(storedShortName($userId))->toBeNull();
})->with([
    'chybí pád' => [['dative' => null], 422, null],
    'prázdný pád' => [['genitive' => ''], 422, null],
    'moc dlouhé' => [['accusative' => str_repeat('a', 121)], 422, null],
    'řídicí znak' => [['instrumental' => "Horá\x07kovou"], 422, 'invalid_name_forms'],
    'iniciála o třech znacích' => [['initial' => 'Hor'], 422, 'invalid_name_forms'],
]);

it('účet bez jména tvary mít nemůže', function () {
    $token = SignIns::newUser($this);

    $this->withToken($token)->putJson('/api/me/name-forms', nameFormsBody(), ['Idempotency-Key' => (string) Str::uuid7()])
        ->assertStatus(422)->assertJsonPath('code', 'name_required');
});

it('bez přihlášení tvary nejdou ani číst, ani opravit', function () {
    $this->getJson('/api/me/name-forms')->assertUnauthorized();
    $this->putJson('/api/me/name-forms', nameFormsBody(), ['Idempotency-Key' => (string) Str::uuid7()])->assertUnauthorized();
});

it('registrace bez rodu se nedokončí: žádný účet, kód z SMS platí dál', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $code = SignIns::lastCode($phone);
    $body = ['phone' => $phone, 'code' => $code, 'device' => SignIns::device(), ...SignIns::acceptance()];
    unset($body['gender']);

    $this->postJson('/api/auth/phone', $body)->assertStatus(422)->assertJsonPath('code', 'gender_required');
    $this->postJson('/api/auth/phone', [...$body, 'gender' => null])->assertStatus(422)->assertJsonPath('code', 'gender_required');
    expect(DB::connection('pgsql_owner')->table('user_identities')->where('identifier', $phone)->exists())->toBeFalse();

    $registered = $this->postJson('/api/auth/phone', [...$body, 'gender' => 'male'])->assertCreated();
    $this->withToken((string) $registered->json('token'))->getJson('/api/me')->assertJsonPath('gender', 'male');
});

it('neznámý rod je chyba ověření', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    $this->postJson('/api/auth/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(), ...SignIns::acceptance(), 'gender' => 'other'])
        ->assertStatus(422)->assertJsonValidationErrors('gender');
});

it('chybějící souhlasy mají přednost před chybějícím rodem', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    $this->postJson('/api/auth/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device()])
        ->assertStatus(422)->assertJsonPath('code', 'consents_required');
});

it('přihlášení existujícího účtu rod nežádá', function () {
    $phone = SignIns::freshPhone();
    SignIns::phone($this, $phone)->assertCreated();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    $this->postJson('/api/auth/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device()])->assertOk();
});
