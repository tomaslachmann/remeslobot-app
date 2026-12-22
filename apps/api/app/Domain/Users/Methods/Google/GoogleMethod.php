<?php

namespace App\Domain\Users\Methods\Google;

use App\Domain\Users\Internal\OidcSignIn;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\SignIn\SignInOrigin;
use Closure;

/** Přihlášení přes Google: ID token z aplikace, příjemce je OAuth klient (`services.google.client_ids`). */
final readonly class GoogleMethod implements SignInMethod
{
    public const string KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    public function __construct(private OidcSignIn $oidc) {}

    public function name(): string
    {
        return 'google';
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
        return $this->oidc->verify($credentials, $then, self::KEYS_URL, ['https://accounts.google.com', 'accounts.google.com'], 'services.google.client_ids');
    }
}
