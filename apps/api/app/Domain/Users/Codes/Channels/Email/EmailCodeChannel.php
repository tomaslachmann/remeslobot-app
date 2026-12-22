<?php

namespace App\Domain\Users\Codes\Channels\Email;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Codes\Channels\CodeChannel;
use App\Domain\Users\Email\AccountEmail;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Support\Codes\DailyCap;

/**
 * Kód v e-mailu při registraci (#210). Ovladač, který nedoručuje (falešný mimo `local` a `testing`, SES bez údajů),
 * kód odmítne dřív, než se cokoli zapíše. Když se výsledek odeslání neví, kód platí: e-mail mohl dojít.
 */
final readonly class EmailCodeChannel implements CodeChannel
{
    /** Ne jen `email`: to je i sloupec a pole účtu a kontrola, že jádro nezná jména modulů, by ho v jádře hlásila. */
    public const string NAME = 'email_code';

    private const string SUBJECT = 'Kód k ověření e-mailu';

    public function name(): string
    {
        return self::NAME;
    }

    public function normalize(string $address): string
    {
        return AccountEmail::normalize($address);
    }

    public function assertReachable(string $address): void
    {
        if (! self::driver()->delivers()) {
            throw SignInRejected::codeNotSent();
        }
    }

    public function send(string $address, string $code): void
    {
        $minutes = intdiv(SignInSettings::positive('code.valid_seconds'), 60);
        $result = self::driver()->send(EmailMessage::system($address, self::SUBJECT,
            "Kód pro ověření e-mailu v Remeslobotovi: {$code}. Platí {$minutes} minut. Pokud ses neregistroval, e-mail ignoruj."));
        if ($result->status === OutboundStatus::Failed) {
            throw SignInRejected::codeNotSent();
        }
    }

    public function dailyCap(): DailyCap
    {
        return new DailyCap('email-global', 'sign_in.limits.email_codes_per_day', 'Vyčerpaný globální denní strop e-mailů s kódem.');
    }

    public function addressLimitReached(int $retryAfter): SignInRejected
    {
        return SignInRejected::emailDailyLimit($retryAfter);
    }

    /** Až při použití: registr kanálů je singleton a držel by ovladač, který platil při jeho sestavení. */
    private static function driver(): EmailDriver
    {
        return app(EmailDriver::class);
    }
}
