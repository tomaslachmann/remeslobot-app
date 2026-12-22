<?php

namespace App\Domain\Users\Codes\Channels\Sms;

use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsSender;
use App\Domain\Users\Codes\Channels\CodeChannel;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Codes\DailyCap;

/** Kód v SMS: jen na mobilní čísla z povolených regionů ({@see PhoneNumbers::assertTextable()}, #13). */
final readonly class SmsCodeChannel implements CodeChannel
{
    public const string NAME = 'sms';

    public function name(): string
    {
        return self::NAME;
    }

    public function normalize(string $address): string
    {
        return PhoneNumbers::normalize($address);
    }

    public function assertReachable(string $address): void
    {
        PhoneNumbers::assertTextable($address);
    }

    public function send(string $address, string $code): void
    {
        // Ovladač až při odeslání: registr kanálů je singleton a držel by ten, který platil při jeho sestavení.
        app(SmsSender::class)->send(SmsMessage::code($address, "Kód pro přihlášení do Remeslobota: {$code}"));
    }

    public function dailyCap(): DailyCap
    {
        return new DailyCap('sms-global', 'sign_in.limits.codes_per_day', 'Vyčerpaný globální denní strop SMS s kódem.');
    }

    public function addressLimitReached(int $retryAfter): SignInRejected
    {
        return SignInRejected::dailyLimit($retryAfter);
    }
}
