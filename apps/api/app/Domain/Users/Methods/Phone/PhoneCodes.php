<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Users\Codes\Channels\Sms\SmsCodeChannel;
use App\Domain\Users\Codes\VerificationCodes;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;

/** Kód z SMS pro přihlášení a ověření telefonu (#13): společné kódy ({@see VerificationCodes}) v kanálu SMS. */
final readonly class PhoneCodes
{
    public function __construct(private VerificationCodes $codes) {}

    /** @throws SignInRejected neplatné, nepodporované nebo zamčené číslo, kód poslaný před chvílí, denní strop čísla či platformy */
    public function send(string $phone, SignInOrigin $origin): void
    {
        $this->codes->send(SmsCodeChannel::NAME, $phone, $origin);
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $then  dostane číslo v E.164
     * @return T
     *
     * @throws SignInRejected neplatné číslo, špatný či prošlý kód nebo zamčené číslo
     *
     * @param-immediately-invoked-callable $then
     */
    public function verify(string $phone, string $code, SignInOrigin $origin, Closure $then): mixed
    {
        return $this->codes->verify(SmsCodeChannel::NAME, $phone, $code, $origin, $then);
    }
}
