<?php

namespace App\Domain\Users\Methods\Apple;

use App\Domain\Users\Internal\OidcSignIn;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\SignIn\SignInOrigin;
use Closure;

/** Sign in with Apple: ID token z aplikace, příjemce je bundle ID (`services.apple.client_ids`). */
final readonly class AppleMethod implements SignInMethod
{
    public const string KEYS_URL = 'https://appleid.apple.com/auth/keys';

    public function __construct(private OidcSignIn $oidc) {}

    public function name(): string
    {
        return 'apple';
    }

    public function required(): bool
    {
        return false;
    }

    public function registrationNeedsEmail(): bool
    {
        return false;
    }

    public function rules(): array
    {
        return OidcSignIn::RULES;
    }

    /** @param-immediately-invoked-callable $then */
    public function verify(array $credentials, SignInOrigin $origin, Closure $then): mixed
    {
        return $this->oidc->verify($credentials, $then, self::KEYS_URL, ['https://appleid.apple.com'], 'services.apple.client_ids');
    }
}
