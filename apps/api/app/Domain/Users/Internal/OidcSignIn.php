<?php

namespace App\Domain\Users\Internal;

use App\Domain\Users\SignIn\SignInNonces;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;
use Illuminate\Support\Facades\Config;

/**
 * Společný průběh přihlášení přes OpenID Connect (Apple, Google): ověří ID token včetně
 * nonce a teprve pak nonce spotřebuje spolu s přihlášením. Moduly dodají jen své údaje.
 *
 * Kontrakt aplikace (náš požadavek, ne poskytovatelů): poskytovateli předá SHA-256 nonce
 * v hex, takže ID token nese jen otisk a surový nonce zná jen aplikace a server.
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
     * @return T
     *
     * @throws SignInRejected
     *
     * @param-immediately-invoked-callable $then
     */
    public function verify(array $credentials, Closure $then, string $keysUrl, array $issuers, string $clientIdsConfig): mixed
    {
        $idToken = $credentials['id_token'] ?? null;
        $nonce = $credentials['nonce'] ?? null;
        if (! is_string($idToken) || ! is_string($nonce)) {
            throw SignInRejected::invalidCredentials();
        }
        /** @var list<string> $clientIds */
        $clientIds = Config::array($clientIdsConfig, []);
        $subject = $this->verifier->subject($idToken, $keysUrl, $issuers, $clientIds, hash('sha256', $nonce));

        return $this->nonces->consume($nonce, fn () => $then($subject));
    }
}
