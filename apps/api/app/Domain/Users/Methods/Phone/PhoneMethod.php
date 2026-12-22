<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;

/** Telefon a kód z SMS ({@see PhoneCodes}); telefon musí mít každý uživatel. */
final readonly class PhoneMethod implements SignInMethod
{
    public function __construct(private PhoneCodes $codes) {}

    public function name(): string
    {
        return 'phone';
    }

    public function required(): bool
    {
        return true;
    }

    /** Zakladatel 3. 11. 2026 (#210): „Povinný e-mail“. */
    public function registrationNeedsEmail(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32'],
            'code' => ['required', 'string', 'max:16'],
        ];
    }

    /** @param-immediately-invoked-callable $then */
    public function verify(array $credentials, SignInOrigin $origin, Closure $then): mixed
    {
        $phone = $credentials['phone'] ?? null;
        $code = $credentials['code'] ?? null;
        if (! is_string($phone) || ! is_string($code)) {
            throw SignInRejected::invalidCredentials();
        }
        $phone = PhoneNumbers::normalize($phone);

        return $this->codes->verify($phone, $code, $origin, fn () => $then($phone));
    }
}
