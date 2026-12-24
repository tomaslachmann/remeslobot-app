<?php

namespace App\Domain\Users\Methods\Apple;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Tokeny Sign in with Apple přes REST API Applu (https://developer.apple.com/documentation/signinwithapplerestapi):
 * výměna jednorázového kódu z aplikace (platí 5 minut) a zrušení přihlášení. Server se prokazuje krátkým JWT, který
 * podepíše klíčem „Sign in with Apple“. Token, kód ani klíč nejsou ve výjimce ani v logu.
 */
final class AppleTokens
{
    public const string ISSUER = 'https://appleid.apple.com';

    public const string TOKEN_URL = self::ISSUER.'/auth/token';

    public const string REVOKE_URL = self::ISSUER.'/auth/revoke';

    /** Podpis platí jen pro jeden požadavek; Apple dovoluje až půl roku. */
    private const int SECRET_SECONDS = 300;

    public function configured(): bool
    {
        return self::setting('team_id') !== '' && self::setting('key_id') !== '' && self::setting('private_key') !== '';
    }

    /**
     * Token, kterým jde přihlášení později zrušit, nebo `null`, když Apple kód odmítl (vypršel, už se použil).
     * Cokoli jiného (Apple neodpověděl, `invalid_client` při špatném klíči či ID) vyhodí `RuntimeException`.
     */
    public function exchange(string $clientId, string $code): ?string
    {
        $response = $this->post(self::TOKEN_URL, $clientId, ['code' => $code, 'grant_type' => 'authorization_code']);
        if ($response->status() === 400 && $response->json('error') === 'invalid_grant') {
            return null;
        }
        $token = $response->successful() ? $response->json('refresh_token') : null;

        return is_string($token) && $token !== '' ? $token : throw self::refused('Apple nevydal token', $response);
    }

    /**
     * Zruší přihlášení; už zrušený token Apple přijme znovu. Když Apple zrušení nepotvrdí nebo chybí nastavení,
     * vyhodí `RuntimeException`.
     */
    public function revoke(string $clientId, string $refreshToken): void
    {
        $response = $this->post(self::REVOKE_URL, $clientId, ['token' => $refreshToken, 'token_type_hint' => 'refresh_token']);
        if (! $response->ok()) {
            throw self::refused('Apple nezrušil přihlášení', $response);
        }
    }

    /** Chyba se stavem a kódem od Applu (`invalid_client`), bez zbytku odpovědi. */
    private static function refused(string $what, Response $response): RuntimeException
    {
        $code = $response->json('error');

        return new RuntimeException("{$what}, stav {$response->status()}, chyba ".(is_string($code) ? mb_substr($code, 0, 40) : 'neznámá').'.');
    }

    /** @param  array<string, string>  $fields */
    private function post(string $url, string $clientId, array $fields): Response
    {
        return Http::asForm()->timeout(5)->post($url, ['client_id' => $clientId, 'client_secret' => self::secret($clientId), ...$fields]);
    }

    private static function secret(string $clientId): string
    {
        $now = now()->getTimestamp();

        return JWT::encode([
            'iss' => self::setting('team_id'), 'iat' => $now, 'exp' => $now + self::SECRET_SECONDS, 'aud' => self::ISSUER, 'sub' => $clientId,
        ], self::key(), 'ES256', self::setting('key_id'));
    }

    private static function key(): OpenSSLAsymmetricKey
    {
        $pem = base64_decode(self::setting('private_key'), true);
        $key = $pem === false || $pem === '' ? false : openssl_pkey_get_private($pem);

        return $key === false ? throw new RuntimeException('APPLE_SIGN_IN_PRIVATE_KEY_BASE64 není soukromý klíč .p8 v base64.') : $key;
    }

    private static function setting(string $name): string
    {
        $value = config("services.apple.{$name}");

        return is_string($value) ? $value : '';
    }
}
