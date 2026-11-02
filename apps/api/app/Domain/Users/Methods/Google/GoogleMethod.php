<?php

namespace App\Domain\Users\Methods\Google;

use App\Domain\Users\Internal\OidcVerifier;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;

/** Přihlášení přes Google: ID token z aplikace, příjemce je OAuth klient (`services.google.client_ids`). */
final readonly class GoogleMethod implements SignInMethod
{
    public const string KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    public function __construct(private OidcVerifier $verifier) {}

    public function name(): string
    {
        return 'google';
    }

    public function required(): bool
    {
        return false;
    }

    public function verify(array $credentials, Closure $then): mixed
    {
        $idToken = $credentials['id_token'] ?? null;
        if (! is_string($idToken)) {
            throw SignInRejected::invalidCredentials();
        }
        /** @var list<string> $clientIds */
        $clientIds = config('services.google.client_ids', []);

        return $then($this->verifier->subject($idToken, self::KEYS_URL, ['https://accounts.google.com', 'accounts.google.com'], $clientIds));
    }
}
