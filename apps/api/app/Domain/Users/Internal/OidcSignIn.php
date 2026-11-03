<?php

namespace App\Domain\Users\Internal;

use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;

/**
 * Společný průběh přihlášení přes OpenID Connect (Apple, Google): ověří ID token včetně
 * nonce a teprve pak nonce spotřebuje spolu s přihlášením. Moduly dodají jen své údaje.
 */
final readonly class OidcSignIn
{
    /** Údaje z aplikace: ID token od poskytovatele a nonce, který vydal server (`/auth/nonce`). */
    public const array RULES = [
        'id_token' => ['required', 'string', 'max:8192'],
        'nonce' => ['required', 'string', 'max:128'],
    ];

    public function __construct(private OidcVerifier $verifier, private SignInNonces $nonces) {}

    /**
     * @template T
     *
     * @param  array<string, mixed>  $credentials
     * @param  Closure(string): T  $then
     * @param  list<string>  $issuers
     * @param  Closure(string): string  $nonceClaim  jak poskytovatel vloží nonce do tokenu
     * @return T
     */
    public function verify(array $credentials, Closure $then, string $keysUrl, array $issuers, string $clientIdsConfig, Closure $nonceClaim): mixed
    {
        $idToken = $credentials['id_token'] ?? null;
        $nonce = $credentials['nonce'] ?? null;
        if (! is_string($idToken) || ! is_string($nonce)) {
            throw SignInRejected::invalidCredentials();
        }
        /** @var list<string> $clientIds */
        $clientIds = config($clientIdsConfig, []);
        $subject = $this->verifier->subject($idToken, $keysUrl, $issuers, $clientIds, $nonceClaim($nonce));

        return $this->nonces->consume($nonce, fn () => $then($subject));
    }
}
