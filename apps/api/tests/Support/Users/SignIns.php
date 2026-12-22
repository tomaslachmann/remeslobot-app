<?php

namespace Tests\Support\Users;

use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Sms\SmsSender;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Přihlášení přes API tak, jak ho dělá mobil: kód z fake SMS, zařízení, souhlasy. */
final class SignIns
{
    /** Jména souhlasů, které uživatel odškrtne; posílají se s aktuálním zněním ({@see acceptance()}). */
    public const array CONSENTS = ['terms', 'ai_assistant'];

    /**
     * Přijetí souhlasů tak, jak ho pošle mobil (#177): každý s verzí a otiskem aktuálního
     * znění a k tomu texty obrazovky registrace, rod a e-mail. Otisk test počítá sám z obsahu znění.
     * Bez jmen (existující uživatel) nepošle nic.
     *
     * @param  list<string>  $consents
     * @return array<string, mixed>
     */
    public static function acceptance(array $consents = self::CONSENTS): array
    {
        if ($consents === []) {
            return [];
        }

        $registry = app(Consents::class);

        return [
            'gender' => 'female',
            'email' => 'jana.hajkova@example.cz',
            'consents' => array_map(fn (string $name) => ['name' => $name, ...self::reference($registry->get($name)->current())], $consents),
            'registration_texts' => self::reference(app(RegistrationScreen::class)->current()),
        ];
    }

    /** @return array{version: string, hash: string} */
    public static function reference(LegalText $text): array
    {
        return ['version' => $text->version, 'hash' => $text->hash()];
    }

    /** @return array{id: string, platform: string} */
    public static function device(string $platform = 'ios'): array
    {
        return ['id' => (string) Str::uuid7(), 'platform' => $platform];
    }

    /** @return TestResponse<Response> */
    public static function requestCode(TestCase $test, string $phone, string $path = '/api/auth/phone/code'): TestResponse
    {
        return $test->postJson($path, ['phone' => $phone]);
    }

    /** Poslední kód z fake SMS na číslo. */
    public static function lastCode(string $phone): string
    {
        $sms = app(SmsSender::class);
        Assert::assertInstanceOf(FakeSmsSender::class, $sms);
        $text = $sms->lastTo(PhoneNumbers::normalize($phone));
        Assert::assertIsString($text, 'Na číslo nepřišla SMS.');
        Assert::assertSame(1, preg_match('/(\d+)$/', $text, $code));

        return $code[1];
    }

    /**
     * @param  list<string>  $consents  jména odškrtnutých souhlasů ({@see acceptance()})
     * @param  array{id: string, platform: string}|null  $device
     * @return TestResponse<Response>
     */
    public static function withCode(TestCase $test, string $phone, string $code, array $consents = [], ?array $device = null): TestResponse
    {
        return $test->postJson('/api/auth/phone', [
            'phone' => $phone, 'code' => $code, 'device' => $device ?? self::device(), ...self::acceptance($consents),
        ]);
    }

    /**
     * Pošle kód a přihlásí se jím.
     *
     * @param  list<string>  $consents
     * @param  array{id: string, platform: string}|null  $device
     * @return TestResponse<Response>
     */
    public static function phone(TestCase $test, string $phone, array $consents = self::CONSENTS, ?array $device = null): TestResponse
    {
        self::requestCode($test, $phone)->assertStatus(202);

        return self::withCode($test, $phone, self::lastCode($phone), $consents, $device);
    }

    /** Zaregistruje nového uživatele telefonem a vrátí jeho token. */
    public static function newUser(TestCase $test, ?string $phone = null): string
    {
        $response = self::phone($test, $phone ?? self::freshPhone())->assertCreated();

        return (string) $response->json('token');
    }

    /** Platné české mobilní číslo, které v testu ještě nikdo nepoužil. */
    public static function freshPhone(): string
    {
        static $next = 0;

        return '+420777'.str_pad((string) (100000 + ++$next * 7 + random_int(0, 6)), 6, '0', STR_PAD_LEFT);
    }
}
