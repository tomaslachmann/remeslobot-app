<?php

namespace App\Domain\Users\Internal;

use App\Domain\Users\SignIn\SignInRejected;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Ověření ID tokenu OpenID Connect proti veřejným klíčům poskytovatele (JWKS): podpis RS256,
 * platnost, vydavatel, příjemce (ID aplikace) a nonce. Bez nastavených příjemců neprojde nic.
 * Klíče jsou hodinu v cache; token s neznámým `kid` (poskytovatel klíče vyměnil) je jednou
 * stáhne znovu, nejvýš jednou za minutu.
 */
final class OidcVerifier
{
    private const int KEYS_CACHE_SECONDS = 3600;

    private const int REFRESH_COOLDOWN_SECONDS = 60;

    /**
     * @param  list<string>  $issuers
     * @param  list<string>  $audiences
     * @param  string  $nonce  očekávaná hodnota claimu `nonce`
     *
     * @throws SignInRejected
     */
    public function subject(string $idToken, string $keysUrl, array $issuers, array $audiences, string $nonce): string
    {
        if ($audiences === []) {
            throw SignInRejected::invalidIdentityToken();
        }
        try {
            $claims = JWT::decode($idToken, JWK::parseKeySet($this->keys($keysUrl, self::keyId($idToken)), 'RS256'));
        } catch (SignInRejected $e) {
            throw $e;
        } catch (Throwable) {
            throw SignInRejected::invalidIdentityToken();
        }
        $audience = array_filter(is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null], 'is_string');
        $subject = $claims->sub ?? null;
        $claimedNonce = $claims->nonce ?? null;
        if (! in_array($claims->iss ?? null, $issuers, true) || array_intersect($audience, $audiences) === []
            || ! is_string($subject) || $subject === '' || ! is_string($claimedNonce) || ! hash_equals($nonce, $claimedNonce)) {
            throw SignInRejected::invalidIdentityToken();
        }

        return $subject;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SignInRejected
     */
    private function keys(string $url, ?string $keyId): array
    {
        $cacheKey = 'oidc-keys:'.sha1($url);
        $keys = $this->cached($cacheKey, $url);
        if ($keyId !== null && ! in_array($keyId, self::keyIds($keys), true)
            && Cache::add('oidc-keys-refresh:'.sha1($url), true, self::REFRESH_COOLDOWN_SECONDS)) {
            Cache::forget($cacheKey);
            $keys = $this->cached($cacheKey, $url);
        }

        return $keys;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SignInRejected
     */
    private function cached(string $cacheKey, string $url): array
    {
        try {
            // Closure odmítnutí nehází: Cache::remember ji PHPStan bere jako volanou později.
            // Neplatné klíče vrátí null, který se nekešuje (remember ho při dalším čtení načte znovu).
            $keys = Cache::remember($cacheKey, self::KEYS_CACHE_SECONDS, function () use ($url) {
                $keys = Http::timeout(5)->get($url)->throw()->json();

                return is_array($keys) ? $keys : null;
            });
        } catch (Throwable $e) {
            report($e);

            throw SignInRejected::invalidIdentityToken();
        }

        /** @var array<string, mixed> */
        return is_array($keys) ? $keys : throw SignInRejected::invalidIdentityToken();
    }

    /**
     * @param  array<string, mixed>  $keys
     * @return list<string>
     */
    private static function keyIds(array $keys): array
    {
        $ids = [];
        foreach (is_array($keys['keys'] ?? null) ? $keys['keys'] : [] as $key) {
            if (is_array($key) && is_string($key['kid'] ?? null)) {
                $ids[] = $key['kid'];
            }
        }

        return $ids;
    }

    /** `kid` z hlavičky tokenu (bez ověření; jen k výběru klíče). */
    private static function keyId(string $idToken): ?string
    {
        $header = json_decode((string) base64_decode(strtr(explode('.', $idToken)[0], '-_', '+/'), true), true);

        return is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : null;
    }
}
