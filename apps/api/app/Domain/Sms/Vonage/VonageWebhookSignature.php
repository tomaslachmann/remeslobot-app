<?php

namespace App\Domain\Sms\Vonage;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Podepsaný webhook Vonage Messages API (dokumentace Vonage „Signed webhooks“, #1033): JWT
 * z hlavičky `Authorization` podepsaný HS256 tajemstvím podpisu účtu, claim `payload_hash`
 * je SHA-256 těla požadavku a `iat` nejvýš 5 minut starý (stejné okno jako #1008).
 * Bez tajemství neprojde nic. Důvod odmítnutí se nevrací ani neloguje.
 */
final class VonageWebhookSignature
{
    public const int MAX_AGE_SECONDS = 300;

    public function valid(?string $token, string $body): bool
    {
        $secret = config('vonage.signature_secret');
        if (! is_string($secret) || $secret === '' || $token === null || $token === '') {
            return false;
        }
        try {
            // Knihovna ověří podpis v konstantním čase, vynutí HS256 (žádné `none` ani RS*)
            // a odmítne `iat` z budoucnosti.
            $claims = JWT::decode($token, new Key($secret, 'HS256'));
        } catch (Throwable) {
            return false;
        }
        $issuedAt = $claims->iat ?? null;
        $payloadHash = $claims->payload_hash ?? null;

        return is_numeric($issuedAt) && time() - (int) $issuedAt <= self::MAX_AGE_SECONDS
            && is_string($payloadHash) && hash_equals(hash('sha256', $body), strtolower($payloadHash));
    }
}
