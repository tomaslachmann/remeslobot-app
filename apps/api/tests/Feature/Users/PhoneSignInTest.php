<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\ProvidesDefaults;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Users\Actions\RecordAccountGender;
use App\Domain\Users\Actions\RenameUser;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiContract;
use Tests\Support\Users\SignIns;

it('správný kód z SMS vydá token a založí firmu s uživatelem jako vlastníkem', function () {
    $phone = '+420 777 123 456';

    $code = SignIns::requestCode($this, $phone);
    $code->assertStatus(202)->assertExactJson(['code_length' => 6, 'expires_in' => 600, 'resend_after' => 60]);
    ApiContract::matches($code, 'POST', '/auth/phone/code');

    $signIn = SignIns::withCode($this, $phone, SignIns::lastCode($phone), SignIns::CONSENTS);
    $signIn->assertCreated()->assertJsonPath('registered', true)->assertJsonPath('missing', []);
    ApiContract::matches($signIn, 'POST', '/auth/{method}');
    expect($signIn->json('token'))->toStartWith('rb_');

    $me = $this->withToken($signIn->json('token'))->getJson('/api/me');
    $me->assertOk()
        ->assertJsonPath('id', $signIn->json('user_id'))
        ->assertJsonPath('missing', [])
        ->assertJsonPath('gender', 'female')
        ->assertJsonCount(1, 'companies')
        ->assertJsonPath('companies.0.role', 'owner')
        ->assertJsonPath('companies.0.name', 'Moje firma');
    ApiContract::matches($me, 'GET', '/me');

    UserContext::run($signIn->json('user_id'), function () {
        expect(DB::table('user_identities')->pluck('identifier')->all())->toBe(['+420777123456'])
            ->and(DB::table('user_consents')->orderBy('kind')->pluck('version', 'kind')->all())->toBe(['ai_assistant' => '2026-12-05.1', 'terms' => '2026-11-03.1'])
            ->and(DB::table('memberships')->pluck('state')->all())->toBe(['active']);
    });
});

it('`/me` nese rod účtu, podle kterého aplikace mluví o tom, kdo čte (#992)', function () {
    $token = SignIns::newUser($this);
    $account = Actor::user($this->withToken($token)->getJson('/api/me')->json('id'));
    app(Actions::class)->run($account, new RenameUser('Jana Horáková'));
    app(Actions::class)->run($account, new RecordAccountGender('female', 'Jana Horáková'));

    $me = $this->withToken($token)->getJson('/api/me');

    $me->assertOk()->assertJsonPath('gender', 'female');
    ApiContract::matches($me, 'GET', '/me');
});

it('odpověď na odeslání kódu nese počet číslic z nastavení a kód v SMS jich má právě tolik', function () {
    config(['sign_in.code.digits' => 4]);
    $phone = SignIns::freshPhone();

    $code = SignIns::requestCode($this, $phone);

    $code->assertStatus(202)->assertJsonPath('code_length', 4);
    ApiContract::matches($code, 'POST', '/auth/phone/code');
    expect(SignIns::lastCode($phone))->toHaveLength(4);
    SignIns::withCode($this, $phone, SignIns::lastCode($phone), SignIns::CONSENTS)->assertCreated();
});

it('existující uživatel se přihlásí bez souhlasů a druhá firma nevznikne', function () {
    $phone = SignIns::freshPhone();
    $first = SignIns::phone($this, $phone)->assertCreated();
    $this->travel(2)->minutes();

    $again = SignIns::phone($this, $phone, consents: []);

    $again->assertOk()->assertJsonPath('registered', false)->assertJsonPath('user_id', $first->json('user_id'));
    ApiContract::matches($again, 'POST', '/auth/{method}');
    $this->withToken($again->json('token'))->getJson('/api/me')->assertJsonCount(1, 'companies');
});

it('po pěti špatných kódech jde další pokus až po 15 minutách', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $correct = SignIns::lastCode($phone);
    $wrong = $correct === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $_) {
        SignIns::withCode($this, $phone, $wrong, SignIns::CONSENTS)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }
    SignIns::withCode($this, $phone, $wrong, SignIns::CONSENTS)
        ->assertStatus(429)->assertJsonPath('code', 'locked')->assertHeader('Retry-After', '900')
        ->assertJsonPath('message', 'Příliš mnoho špatných pokusů, zkus to později.');

    SignIns::withCode($this, $phone, $correct, SignIns::CONSENTS)->assertStatus(429)->assertJsonPath('code', 'locked');
    $this->travel(14)->minutes();
    SignIns::requestCode($this, $phone)->assertStatus(429)->assertJsonPath('code', 'locked');

    $this->travel(61)->seconds();
    SignIns::phone($this, $phone)->assertCreated();
});

it('bez obou souhlasů registrace neskončí a kód platí dál', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $code = SignIns::lastCode($phone);

    SignIns::withCode($this, $phone, $code, ['terms'])->assertStatus(422)->assertJsonPath('code', 'consents_required');
    SignIns::withCode($this, $phone, $code, [])->assertStatus(422)->assertJsonPath('code', 'consents_required');

    expect(DB::scalar('select public.find_user_id_by_phone(?)', [PhoneNumbers::normalize($phone)]))->toBeNull();
    SignIns::withCode($this, $phone, $code, SignIns::CONSENTS)->assertCreated();
});

it('odmítnutý zápis výchozí dohody vrátí celou registraci a kód platí dál (#1791)', function () {
    // Druh, který registr dohod nezná: akce dohody zápis odmítne jako u kteréhokoli vadného vstupu.
    $broken = new class implements ProvidesDefaults
    {
        public function name(): string
        {
            return 'broken_default';
        }

        public function enforced(): bool
        {
            return true;
        }

        public function scopeTypes(): array
        {
            return ['company'];
        }

        public function params(array $params): array
        {
            return $params;
        }

        public function fallback(): ?string
        {
            return null;
        }

        public function stacks(): bool
        {
            return false;
        }

        public function guide(): string
        {
            return '';
        }

        public function defaults(): array
        {
            return [['scope_type' => 'company', 'params' => []]];
        }
    };
    app()->instance(DefaultAgreements::class, new DefaultAgreements(new RuleKinds([$broken])));
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $code = SignIns::lastCode($phone);
    $companies = DB::connection(Connections::OWNER)->table('companies')->count();

    SignIns::withCode($this, $phone, $code, SignIns::CONSENTS)->assertStatus(422)->assertJsonPath('code', 'unknown_rule_kind');

    expect(DB::scalar('select public.find_user_id_by_phone(?)', [PhoneNumbers::normalize($phone)]))->toBeNull()
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe($companies);
    app()->forgetInstance(DefaultAgreements::class);
    SignIns::withCode($this, $phone, $code, SignIns::CONSENTS)->assertCreated();
});

it('použitý kód podruhé neprojde', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $code = SignIns::lastCode($phone);
    SignIns::withCode($this, $phone, $code, SignIns::CONSENTS)->assertCreated();

    SignIns::withCode($this, $phone, $code)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
});

it('prošlý kód neprojde', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $this->travel(11)->minutes();

    SignIns::withCode($this, $phone, SignIns::lastCode($phone), SignIns::CONSENTS)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
});

it('nový kód jde poslat nejdřív po minutě', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    SignIns::requestCode($this, $phone)->assertStatus(429)->assertJsonPath('code', 'too_soon');
    $this->travel(61)->seconds();
    SignIns::requestCode($this, $phone)->assertStatus(202);
});

it('neplatné číslo odmítne bez SMS', function () {
    SignIns::requestCode($this, 'zavolej mi')->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
    SignIns::requestCode($this, '+420 12')->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
});

it('v databázi není telefon ani kód, jen otisky', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone);
    $code = SignIns::lastCode($phone);

    expect(DB::table('sign_in_codes')->get()->toArray())
        ->toContainNoPersonalData([$phone, $code]);
});
