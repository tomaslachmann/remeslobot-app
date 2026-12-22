<?php

use App\Domain\Users\Codes\Channels\Sms\SmsCodeChannel;
use App\Domain\Users\Codes\VerificationCodes;
use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Users\IdentityTokens;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Povinný doklad o ověřeném e-mailu při registraci telefonem (#210, díl C). Přepínač je výchozí vypnutý
 * (zakladatel 22. 12. 2026: „Postavit hned, zapnout s #490“).
 */

const PROVED_EMAIL = 'petr.dvorak@example.cz';

/**
 * Tělo registrace telefonem s čerstvým kódem z SMS a e-mailem.
 *
 * @return array<string, mixed>
 */
function provedRegistration(TestCase $test, string $email = PROVED_EMAIL): array
{
    $phone = SignIns::freshPhone();
    SignIns::requestCode($test, $phone)->assertStatus(202);

    return ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(), ...SignIns::acceptance(), 'email' => $email];
}

/** Doklad, jaký vydá ověření kódu z e-mailu (celou cestu přes kód drží `EmailCodeTest`). */
function emailProof(string $email = PROVED_EMAIL): string
{
    return app(SignInNonces::class)->issue($email);
}

/** ID účtu s tímto číslem, nebo `null`. */
function provedAccount(mixed $phone): ?string
{
    return DB::scalar('select public.find_user_id_by_phone(?)', [$phone]);
}

it('výchozí nastavení doklad nežádá', function () {
    expect(config('sign_in.email_proof_required'))->toBeFalse();

    $this->postJson('/api/auth/phone', provedRegistration($this))->assertCreated();
});

describe('se zapnutou povinností', function () {
    beforeEach(fn () => config(['sign_in.email_proof_required' => true]));

    it('bez platného dokladu registrace neprojde a nic nezaloží', function (Closure $proof) {
        $body = provedRegistration($this);

        $rejected = $this->postJson('/api/auth/phone', [...$body, ...$proof()])
            ->assertStatus(422)->assertJsonPath('code', 'email_unverified')->assertJsonPath('message', 'Ověř nejdřív e-mail.');
        ApiContract::matches($rejected, 'POST', '/auth/{method}');
        expect(provedAccount($body['phone']))->toBeNull();
    })->with([
        'chybí' => [fn () => []],
        'je prázdný' => [fn () => ['email_proof' => '']],
        'vymyšlený' => [fn () => ['email_proof' => Str::random(43)]],
        'k jinému e-mailu' => [fn () => ['email_proof' => emailProof('jiny@example.cz')]],
        'nonce pro Apple a Google' => [fn () => ['email_proof' => app(SignInNonces::class)->issue()]],
    ]);

    it('prošlý doklad neprojde', function () {
        $proof = emailProof();
        $this->travel(11)->minutes();

        $this->postJson('/api/auth/phone', [...provedRegistration($this), 'email_proof' => $proof])
            ->assertStatus(422)->assertJsonPath('code', 'email_unverified');
    });

    it('s dokladem k témuž e-mailu registrace projde, i když se liší velikost písmen, a doklad platí jednou', function () {
        $proof = emailProof();

        $this->postJson('/api/auth/phone', [...provedRegistration($this, ' Petr.Dvorak@Example.CZ '), 'email_proof' => $proof])->assertCreated();
        $this->postJson('/api/auth/phone', [...provedRegistration($this), 'email_proof' => $proof])
            ->assertStatus(422)->assertJsonPath('code', 'email_unverified');
    });

    it('doklad se posoudí před souhlasy a chybějící souhlasy ho nespotřebují', function () {
        $body = provedRegistration($this);
        $withoutConsents = Arr::only($body, ['phone', 'code', 'device', 'email']);

        $this->postJson('/api/auth/phone', $withoutConsents)->assertStatus(422)->assertJsonPath('code', 'email_unverified');
        $proof = emailProof();
        $this->postJson('/api/auth/phone', [...$withoutConsents, 'email_proof' => $proof])->assertStatus(422)->assertJsonPath('code', 'consents_required');
        $this->postJson('/api/auth/phone', [...$body, 'email_proof' => $proof])->assertCreated();
    });

    it('neplatný a chybějící e-mail hlásí dál svůj důvod', function () {
        $body = provedRegistration($this);

        $this->postJson('/api/auth/phone', [...$body, 'email' => 'petr@'])->assertStatus(422)->assertJsonPath('code', 'invalid_email');
        $this->postJson('/api/auth/phone', Arr::except($body, 'email'))->assertStatus(422)->assertJsonPath('code', 'email_required');
    });

    it('přihlášení existujícího účtu doklad nežádá', function () {
        $body = provedRegistration($this);
        $this->postJson('/api/auth/phone', [...$body, 'email_proof' => emailProof()])->assertCreated();
        $this->travel(2)->minutes();
        SignIns::requestCode($this, $body['phone'])->assertStatus(202);

        $this->postJson('/api/auth/phone', [...$body, 'code' => SignIns::lastCode($body['phone'])])->assertOk();
    });

    it('registrace přes Apple a Google doklad nežádá, ani když pošle e-mail', function (string $provider) {
        IdentityTokens::fake();
        $nonce = (string) $this->postJson('/api/auth/nonce')->assertCreated()->json('nonce');

        $this->postJson("/api/auth/{$provider}", [
            'id_token' => IdentityTokens::for($provider, 'sub-'.Str::random(8), $nonce, []), 'nonce' => $nonce,
            'device' => SignIns::device(), ...SignIns::acceptance(), 'email' => PROVED_EMAIL,
        ])->assertCreated();
    })->with(['apple', 'google']);
});

/*
 * Platnost kódu z SMS při registraci (rozhodnutí orchestrátora, #210): 10 minut od posledního správného opsání,
 * nejvýš 30 minut od odeslání. Ověření e-mailu se tak do platnosti vejde.
 */
describe('platnost kódu po správném opsání', function () {
    beforeEach(fn () => config(['sign_in.email_proof_required' => true]));

    /** Opíše správný kód, ale doklad chybí: registrace neprojde a kód platí dál. */
    function enterWithoutProof(TestCase $test, array $body): void
    {
        $test->postJson('/api/auth/phone', $body)->assertStatus(422)->assertJsonPath('code', 'email_unverified');
    }

    function enterWithProof(TestCase $test, array $body): TestResponse
    {
        return $test->postJson('/api/auth/phone', [...$body, 'email_proof' => emailProof()]);
    }

    it('správné opsání v 9. minutě platnost obnoví a registrace v 15. minutě projde', function () {
        $body = provedRegistration($this);
        $this->travel(9)->minutes();
        enterWithoutProof($this, $body);
        $this->travel(6)->minutes();

        enterWithProof($this, $body)->assertCreated();
    });

    it('bez opsání kód po 10 minutách neplatí', function () {
        $body = provedRegistration($this);
        $this->travel(11)->minutes();

        enterWithProof($this, $body)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    });

    it('po 30 minutách od odeslání neplatí, ani když se opisoval průběžně', function () {
        $body = provedRegistration($this);
        foreach ([9, 9, 9] as $minutes) {
            $this->travel($minutes)->minutes();
            enterWithoutProof($this, $body);
        }
        $this->travel(4)->minutes();

        enterWithProof($this, $body)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    });

    it('špatný pokus platnost neprodlouží', function () {
        $body = provedRegistration($this);
        $this->travel(9)->minutes();
        $wrong = $body['code'] === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/phone', [...$body, 'code' => $wrong])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        $this->travel(2)->minutes();

        enterWithProof($this, $body)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    });

    it('odmítnutí vrátí zápisy kroku za kódem a kód platí dál', function () {
        $body = provedRegistration($this);
        $verify = fn (Closure $then) => app(VerificationCodes::class)->verify(SmsCodeChannel::NAME, $body['phone'], $body['code'], new SignInOrigin('192.0.2.10'), $then);
        $before = DB::table('sign_in_nonces')->count();

        expect(fn () => $verify(function () {
            app(SignInNonces::class)->issue();

            throw SignInRejected::consentsRequired();
        }))->toThrow(SignInRejected::class)
            ->and(DB::table('sign_in_nonces')->count())->toBe($before)
            ->and($verify(fn () => true))->toBeTrue();
    });

    it('po úspěšné registraci stejný kód znovu neprojde, ani z jiného zařízení', function () {
        $body = provedRegistration($this);
        enterWithoutProof($this, $body);
        enterWithProof($this, $body)->assertCreated();

        $this->postJson('/api/auth/phone', [...$body, 'device' => SignIns::device()])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    });
});
