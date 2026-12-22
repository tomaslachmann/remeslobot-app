<?php

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\Drivers\Ses\SesEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Users\Codes\Channels\Email\EmailCodeChannel;
use App\Domain\Users\Codes\VerificationCodes;
use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use AsyncAws\Ses\SesClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Tests\Support\ApiContract;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Ověření e-mailu kódem při registraci (#210, díl A2): stejná pravidla jako kód z SMS, jen jiný kanál. Skutečný e-mail
 * neodchází, zprávy čte test z falešného ovladače.
 */

const CODE_EMAIL = 'jana.hajkova@example.cz';

function requestEmailCode(TestCase $test, string $email = CODE_EMAIL, string $ip = '192.0.2.10'): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/email/code', ['email' => $email]);
}

function confirmEmailCode(TestCase $test, string $code, string $email = CODE_EMAIL, string $ip = '192.0.2.10'): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/email/confirm', ['email' => $email, 'code' => $code]);
}

/** Kód z posledního e-mailu na adresu. */
function lastEmailCode(string $email = CODE_EMAIL): string
{
    $sent = array_values(array_filter(app(FakeEmailSender::class)->sent(), fn (EmailMessage $message) => $message->to === $email));
    expect($sent)->not->toBe([])
        ->and(preg_match('/: (\d+)\. Platí/', end($sent)->text, $code))->toBe(1);

    return $code[1];
}

function wrongEmailCode(string $email = CODE_EMAIL): string
{
    return lastEmailCode($email) === '000000' ? '111111' : '000000';
}

/** Kód odmítnutí dokladu, nebo `null`, když doklad pro e-mail platí. */
function emailProofRejection(string $proof, string $email = CODE_EMAIL): ?string
{
    try {
        app(SignInNonces::class)->consume($proof, fn () => true, $email);

        return null;
    } catch (SignInRejected $rejected) {
        return $rejected->reasonCode;
    }
}

/**
 * Ovladač, který vrací předem dané výsledky; `$during` proběhne během každého odeslání.
 *
 * @param  list<DispatchResult>  $results
 * @param  (Closure(EmailMessage): void)|null  $during
 */
function emailCodeDriver(array $results, bool $delivers = true, ?Closure $during = null): void
{
    app()->instance(EmailDriver::class, new class($results, $delivers, $during) implements EmailDriver
    {
        /**
         * @param  list<DispatchResult>  $results
         * @param  (Closure(EmailMessage): void)|null  $during
         */
        public function __construct(private array $results, private readonly bool $delivers, private readonly ?Closure $during) {}

        public function name(): string
        {
            return 'stub';
        }

        public function send(EmailMessage $message): DispatchResult
        {
            $result = array_shift($this->results) ?? throw new LogicException('Další e-mail, se kterým test nepočítá.');
            if ($this->during !== null) {
                ($this->during)($message);
            }

            return $result;
        }

        public function delivers(): bool
        {
            return $this->delivers;
        }

        public function senderAddress(string $companyId): ?string
        {
            return null;
        }
    });
}

it('pošle kód se schváleným předmětem a textem a správný kód vydá doklad', function () {
    $sent = requestEmailCode($this);
    $sent->assertStatus(202)->assertExactJson(['code_length' => 6, 'expires_in' => 600, 'resend_after' => 60]);
    ApiContract::matches($sent, 'POST', '/auth/email/code');
    $code = lastEmailCode();
    $message = app(FakeEmailSender::class)->sent()[0];

    expect($message->subject)->toBe('Kód k ověření e-mailu')
        ->and($message->text)->toBe("Kód pro ověření e-mailu v Remeslobotovi: {$code}. Platí 10 minut. Pokud ses neregistroval, e-mail ignoruj.")
        ->and($message->companyId)->toBeNull()
        ->and($code)->toHaveLength(6);

    $confirmed = confirmEmailCode($this, $code);
    $confirmed->assertOk()->assertJsonPath('expires_in', 600);
    ApiContract::matches($confirmed, 'POST', '/auth/email/confirm');
    expect(emailProofRejection($confirmed->json('email_proof')))->toBeNull();
});

it('doklad platí jen jednou, jen pro svůj e-mail a jen do vypršení', function () {
    requestEmailCode($this);
    $proof = confirmEmailCode($this, lastEmailCode())->assertOk()->json('email_proof');

    expect(emailProofRejection($proof, 'jiny@example.cz'))->toBe('invalid_nonce')
        ->and(emailProofRejection($proof, ''))->toBe('invalid_nonce')
        ->and(emailProofRejection($proof))->toBeNull()
        ->and(emailProofRejection($proof))->toBe('invalid_nonce');

    $this->travel(61)->seconds();
    requestEmailCode($this)->assertStatus(202);
    $late = confirmEmailCode($this, lastEmailCode())->assertOk()->json('email_proof');
    $this->travel(601)->seconds();
    expect(emailProofRejection($late))->toBe('invalid_nonce');
});

it('nonce pro Apple a Google není doklad o e-mailu', function () {
    expect(emailProofRejection(app(SignInNonces::class)->issue()))->toBe('invalid_nonce');
});

it('kód jedné adresy neplatí pro jinou a použitý podruhé neprojde', function () {
    requestEmailCode($this)->assertStatus(202);
    requestEmailCode($this, 'petr@example.cz')->assertStatus(202);
    $code = lastEmailCode();
    // Náhodná shoda obou kódů by test zkreslila.
    if ($code !== lastEmailCode('petr@example.cz')) {
        confirmEmailCode($this, $code, 'petr@example.cz')->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }

    confirmEmailCode($this, $code, 'nikdo@example.cz')->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    confirmEmailCode($this, $code)->assertOk();
    confirmEmailCode($this, $code)->assertStatus(422)->assertJsonPath('code', 'invalid_code')->assertJsonPath('message', 'Kód nesouhlasí nebo vypršel.');
});

it('různé zápisy téhož e-mailu sdílí kód', function () {
    requestEmailCode($this, ' Jana.Hajkova@Example.CZ ')->assertStatus(202);

    requestEmailCode($this)->assertStatus(429)->assertJsonPath('code', 'too_soon');
    confirmEmailCode($this, lastEmailCode())->assertOk();
});

it('prošlý kód neprojde', function () {
    requestEmailCode($this);
    $this->travel(601)->seconds();

    confirmEmailCode($this, lastEmailCode())->assertStatus(422)->assertJsonPath('code', 'invalid_code');
});

it('nový kód jde poslat po minutě a starý tím přestane platit', function () {
    requestEmailCode($this)->assertStatus(202);
    $first = lastEmailCode();
    requestEmailCode($this)->assertStatus(429)->assertJsonPath('code', 'too_soon');
    $this->travel(61)->seconds();
    requestEmailCode($this)->assertStatus(202);

    if ($first !== lastEmailCode()) {
        confirmEmailCode($this, $first)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }
    confirmEmailCode($this, lastEmailCode())->assertOk();
});

it('pět špatných kódů zamkne e-mail jen pro adresu útočníka a jiný e-mail nechá být', function () {
    requestEmailCode($this)->assertStatus(202);
    requestEmailCode($this, 'petr@example.cz')->assertStatus(202);
    foreach (range(1, 4) as $_) {
        confirmEmailCode($this, wrongEmailCode(), ip: '198.51.100.7')->assertStatus(422);
    }
    confirmEmailCode($this, wrongEmailCode(), ip: '198.51.100.7')->assertStatus(429)->assertJsonPath('code', 'locked')
        ->assertHeader('Retry-After', '900')->assertJsonPath('message', 'Příliš mnoho špatných pokusů, zkus to později.');

    confirmEmailCode($this, lastEmailCode(), ip: '198.51.100.7')->assertStatus(429)->assertJsonPath('code', 'locked');
    confirmEmailCode($this, lastEmailCode('petr@example.cz'), 'petr@example.cz', '198.51.100.7')->assertOk();
    confirmEmailCode($this, lastEmailCode())->assertOk();
});

it('na jeden e-mail odejde za den nejvýš pět kódů', function () {
    foreach (range(1, 5) as $_) {
        requestEmailCode($this)->assertStatus(202);
        $this->travel(61)->seconds();
    }

    requestEmailCode($this)->assertStatus(429)->assertJsonPath('code', 'daily_limit')
        ->assertJsonPath('message', 'Na tento e-mail dnes už další kód nepošleme.');
    requestEmailCode($this, 'petr@example.cz')->assertStatus(202);
});

it('globální strop a limit adresy počítá e-mail zvlášť od SMS', function () {
    config(['sign_in.limits.email_codes_per_day' => 1, 'sign_in.limits.codes_per_ip_per_hour' => 2]);
    Log::spy();

    requestEmailCode($this, ip: '127.0.0.1')->assertStatus(202);
    requestEmailCode($this, 'petr@example.cz', '127.0.0.1')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    Log::shouldHaveReceived('critical')->once();
    requestEmailCode($this, 'eva@example.cz', '127.0.0.1')->assertStatus(429);

    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(202);
    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(202);
    SignIns::requestCode($this, SignIns::freshPhone())->assertStatus(429);
});

it('neplatný a chybějící e-mail odmítne bez odeslání', function () {
    $invalid = requestEmailCode($this, 'jana@')->assertStatus(422)->assertJsonPath('code', 'invalid_email')
        ->assertJsonPath('message', 'Tohle není platná e-mailová adresa.');
    ApiContract::matches($invalid, 'POST', '/auth/email/code');
    $this->postJson('/api/auth/email/code', [])->assertStatus(422)->assertJsonPath('errors.email', ['Pole e-mail je povinné.']);

    expect(app(FakeEmailSender::class)->sent())->toBe([]);
});

it('odmítnuté odeslání řekne, že kód neodešel, a nový jde poslat hned', function () {
    config(['sign_in.limits.codes_per_phone_per_day' => 1]);
    emailCodeDriver([DispatchResult::failed('email_message_rejected'), DispatchResult::sent('stub', '1')]);

    requestEmailCode($this)->assertStatus(422)->assertJsonPath('code', 'code_not_sent')
        ->assertJsonPath('message', 'Kód se nepodařilo poslat. Zkus to znovu.');
    expect(DB::table('sign_in_codes')->sole())->code_hash->toBeNull()->sent_count->toBe(0);
    requestEmailCode($this)->assertStatus(202);
});

it('odmítnuté odeslání nezruší novější kód téhož e-mailu', function () {
    $newer = false;
    // Během prvního odeslání si člověk vyžádá další kód; ten odejde, první pak poskytovatel odmítne.
    emailCodeDriver([DispatchResult::failed('email_message_rejected'), DispatchResult::sent('stub', '1')], during: function (EmailMessage $message) use (&$newer) {
        app(FakeEmailSender::class)->send($message);
        if (! $newer) {
            $newer = true;
            $this->travel(61)->seconds();
            app(VerificationCodes::class)->send(EmailCodeChannel::NAME, $message->to, new SignInOrigin('192.0.2.10'));
        }
    });

    requestEmailCode($this)->assertStatus(422)->assertJsonPath('code', 'code_not_sent');
    confirmEmailCode($this, lastEmailCode())->assertOk();
});

it('odmítnuté odeslání se do globálního stropu počítá dál', function () {
    config(['sign_in.limits.email_codes_per_day' => 1]);
    emailCodeDriver([DispatchResult::failed('email_message_rejected')]);

    requestEmailCode($this)->assertStatus(422)->assertJsonPath('code', 'code_not_sent');
    requestEmailCode($this)->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});

it('potvrzení kódů z jedné adresy má limit za minutu', function () {
    config(['sign_in.limits.attempts_per_ip_per_minute' => 2]);

    confirmEmailCode($this, '000000', 'jana@example.cz')->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    confirmEmailCode($this, '000000', 'petr@example.cz')->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    confirmEmailCode($this, '000000', 'eva@example.cz')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});

it('odpověď neprozradí, že e-mail patří existujícímu účtu', function () {
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);
    $this->postJson('/api/auth/phone', ['phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(), ...SignIns::acceptance(), 'email' => CODE_EMAIL])
        ->assertCreated();

    $known = requestEmailCode($this)->assertStatus(202);
    $unknown = requestEmailCode($this, 'nikdo@example.cz')->assertStatus(202);

    expect($known->json())->toBe($unknown->json());
});

it('když se výsledek odeslání neví, kód platí dál', function () {
    emailCodeDriver([DispatchResult::unknown()]);

    requestEmailCode($this)->assertStatus(202);
    expect(DB::table('sign_in_codes')->sole()->code_hash)->not->toBeNull();
});

it('ovladač, který nedoručuje, kód odmítne a nic nezapíše', function () {
    emailCodeDriver([], delivers: false);

    requestEmailCode($this)->assertStatus(422)->assertJsonPath('code', 'code_not_sent');
    expect(DB::table('sign_in_codes')->count())->toBe(0);
});

it('v databázi není e-mail ani kód, jen otisky', function () {
    requestEmailCode($this);

    expect(DB::table('sign_in_codes')->get()->toArray())->toContainNoPersonalData([CODE_EMAIL, lastEmailCode()]);
});

it('SES pošle systémový e-mail z vlastní adresy a bez štítků firmy', function () {
    config(['email.system_from' => 'kod@remeslobot.test', 'email.ses.key' => 'AKIATESTKEY000000000', 'email.ses.secret' => 'smysleny-tajny-klic']);
    $bodies = [];
    app()->instance(SesClient::class, SesEmailSender::client(new MockHttpClient(function (string $method, string $url, array $options) use (&$bodies) {
        $bodies[] = json_decode((string) $options['body'], true);

        return new JsonMockResponse(['MessageId' => 'ses-1']);
    })));

    app(SesEmailSender::class)->send(EmailMessage::system(CODE_EMAIL, 'Předmět', 'Text'));

    expect($bodies)->toHaveCount(1)
        ->and($bodies[0]['FromEmailAddress'])->toBe('kod@remeslobot.test')
        ->and($bodies[0])->not->toHaveKey('EmailTags');
});
