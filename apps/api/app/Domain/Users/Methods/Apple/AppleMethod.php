<?php

namespace App\Domain\Users\Methods\Apple;

use App\Domain\Users\Internal\OidcVerifier;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;

/** Sign in with Apple: ID token z aplikace, příjemce je bundle ID (`services.apple.client_ids`). */
final readonly class AppleMethod implements SignInMethod
{
    public const string KEYS_URL = 'https://appleid.apple.com/auth/keys';

    public function __construct(private OidcVerifier $verifier) {}

    public function name(): string
    {
        return 'apple';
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
        $clientIds = config('services.apple.client_ids', []);

        return $then($this->verifier->subject($idToken, self::KEYS_URL, ['https://appleid.apple.com'], $clientIds));
    }
}
