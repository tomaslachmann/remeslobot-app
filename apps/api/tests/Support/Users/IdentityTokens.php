<?php

namespace Tests\Support\Users;

use App\Domain\Users\Methods\Apple\AppleMethod;
use App\Domain\Users\Methods\Google\GoogleMethod;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;

/**
 * ID tokeny Apple a Google podepsané testovacím klíčem; jeho veřejnou část vrací
 * podvržené JWKS poskytovatelů (Http::fake), takže se nic nevolá ven.
 */
final class IdentityTokens
{
    public const string APPLE_CLIENT = 'cz.remeslobot.app';

    public const string GOOGLE_CLIENT = 'remeslobot.apps.googleusercontent.com';

    private const array ISSUERS = ['apple' => 'https://appleid.apple.com', 'google' => 'https://accounts.google.com'];

    private const array AUDIENCES = ['apple' => self::APPLE_CLIENT, 'google' => self::GOOGLE_CLIENT];

    private static ?OpenSSLAsymmetricKey $key = null;

    private static ?OpenSSLAsymmetricKey $foreignKey = null;

    public static function fake(): void
    {
        config(['services.apple.client_ids' => [self::APPLE_CLIENT], 'services.google.client_ids' => [self::GOOGLE_CLIENT]]);
        Http::preventStrayRequests();
        Http::fake([
            AppleMethod::KEYS_URL => Http::response(self::jwks(self::key())),
            GoogleMethod::KEYS_URL => Http::response(self::jwks(self::key())),
        ]);
    }

    /**
     * @param  string  $nonce  nonce ze serveru; Apple ho v tokenu nese jako SHA-256, Google beze změny
     * @param  array<string, mixed>  $claims  přepíšou výchozí `iss`, `aud`, `sub`, `exp`, `nonce`…
     */
    public static function for(string $provider, string $subject, string $nonce, array $claims = [], bool $foreignKey = false, string $keyId = 'test-key'): string
    {
        $payload = [
            'iss' => self::ISSUERS[$provider], 'aud' => self::AUDIENCES[$provider], 'sub' => $subject,
            'nonce' => $provider === 'apple' ? hash('sha256', $nonce) : $nonce,
            // Knihovna JWT kontroluje čas podle hodin systému, ne podle cestování v čase v testu.
            'iat' => time(), 'exp' => time() + 600, ...$claims,
        ];
        $key = $foreignKey ? (self::$foreignKey ??= self::newKey()) : self::key();
        openssl_pkey_export($key, $pem);

        return JWT::encode($payload, $pem, 'RS256', $keyId);
    }

    private static function key(): OpenSSLAsymmetricKey
    {
        return self::$key ??= self::newKey();
    }

    private static function newKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        return $key instanceof OpenSSLAsymmetricKey ? $key : throw new \RuntimeException('RSA klíč nevznikl.');
    }

    /** @return array{keys: list<array<string, string>>} */
    public static function googleKeysUrl(): string
    {
        return GoogleMethod::KEYS_URL;
    }

    /**
     * JWKS s testovacím klíčem pod daným `kid` (výměna klíčů u poskytovatele).
     *
     * @return array{keys: list<array<string, string>>}
     */
    public static function keySet(string $keyId): array
    {
        $keys = self::jwks(self::key());
        $keys['keys'][0]['kid'] = $keyId;

        return $keys;
    }

    private static function jwks(OpenSSLAsymmetricKey $key): array
    {
        $rsa = openssl_pkey_get_details($key)['rsa'] ?? throw new \RuntimeException('Chybí RSA.');
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['keys' => [['kty' => 'RSA', 'kid' => 'test-key', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]];
    }
}
