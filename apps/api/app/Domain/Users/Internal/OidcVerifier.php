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
 * platnost, vydavatel a příjemce (ID aplikace). Bez nastavených příjemců neprojde nic.
 */
final class OidcVerifier
{
    private const int KEYS_CACHE_SECONDS = 3600;

    /**
     * @param  list<string>  $issuers
     * @param  list<string>  $audiences
     *
     * @throws SignInRejected
     */
    public function subject(string $idToken, string $keysUrl, array $issuers, array $audiences): string
    {
        if ($audiences === []) {
            throw SignInRejected::invalidIdentityToken();
        }
        try {
            $claims = JWT::decode($idToken, JWK::parseKeySet($this->keys($keysUrl), 'RS256'));
        } catch (Throwable) {
            throw SignInRejected::invalidIdentityToken();
        }
        $audience = array_filter(is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null], 'is_string');
        $subject = $claims->sub ?? null;
        if (! in_array($claims->iss ?? null, $issuers, true) || array_intersect($audience, $audiences) === []
            || ! is_string($subject) || $subject === '') {
            throw SignInRejected::invalidIdentityToken();
        }

        return $subject;
    }

    /** @return array<string, mixed> */
    private function keys(string $url): array
    {
        try {
            /** @var array<string, mixed> */
            return Cache::remember('oidc-keys:'.sha1($url), self::KEYS_CACHE_SECONDS, function () use ($url) {
                $keys = Http::timeout(5)->get($url)->throw()->json();

                return is_array($keys) ? $keys : throw SignInRejected::invalidIdentityToken();
            });
        } catch (SignInRejected $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw SignInRejected::invalidIdentityToken();
        }
    }
}
