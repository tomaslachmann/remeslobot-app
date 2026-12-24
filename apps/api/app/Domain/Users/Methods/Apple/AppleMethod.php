<?php

namespace App\Domain\Users\Methods\Apple;

use App\Domain\Users\Internal\OidcSignIn;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\SignIn\SignInOrigin;
use Closure;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Config;

/**
 * Sign in with Apple: ID token z aplikace, příjemce je bundle ID (`services.apple.client_ids`). Aplikace smí poslat
 * i jednorázový kód od Applu (`authorization_code`): po úspěšném přihlášení se vymění za token, kterým se při výmazu
 * účtu přihlášení u Applu zruší ({@see RevokeAppleSignIn}, #1627). Přihlášení na výměně nezávisí.
 */
final readonly class AppleMethod implements SignInMethod
{
    public const string KEYS_URL = 'https://appleid.apple.com/auth/keys';

    public function __construct(private OidcSignIn $oidc, private AppleTokens $tokens) {}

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
        return [...OidcSignIn::RULES, 'authorization_code' => ['nullable', 'string', 'max:1024']];
    }

    /** @param-immediately-invoked-callable $then */
    public function verify(array $credentials, SignInOrigin $origin, Closure $then): mixed
    {
        return $this->oidc->verify($credentials, function (string $subject) use ($credentials, $then) {
            $result = $then($subject);
            $code = $credentials['authorization_code'] ?? null;
            $clientId = self::clientId($credentials['id_token'] ?? null);
            if (is_string($code) && $code !== '' && $clientId !== null && $this->tokens->configured()) {
                KeepAppleToken::dispatch($subject, $clientId, $code)->afterCommit();
            }

            return $result;
        }, self::KEYS_URL, [AppleTokens::ISSUER], 'services.apple.client_ids');
    }

    /** Naše aplikace, pro kterou Apple vydal už ověřený ID token; kód jde vyměnit jen pod ní. */
    private static function clientId(mixed $idToken): ?string
    {
        $claims = is_string($idToken) ? json_decode(JWT::urlsafeB64Decode(explode('.', $idToken)[1] ?? ''), true) : null;
        $audience = is_array($claims) ? $claims['aud'] ?? null : null;

        $clientId = array_find(Config::array('services.apple.client_ids', []), fn (mixed $id): bool => in_array($id, (array) $audience, true));

        return is_string($clientId) ? $clientId : null;
    }
}
