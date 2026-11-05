<?php

namespace App\Domain\Users\Signatures;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\SignatureVerifier;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use OpenSSLAsymmetricKey;

/**
 * Podpis zařízení (#275, research 04 §2b): ECDSA na křivce P-256 se SHA-256, jediná kombinace,
 * kterou nativně umí Secure Enclave i Android Keystore. Veřejný klíč je base64 SubjectPublicKeyInfo
 * (DER), podpis base64 DER (X9.62). Vektory pro telefon jsou
 * v `packages/contracts/signatures/device-signature.json`.
 *
 * Platí klíč kteréhokoli zařízení uživatele. Odhlášené zařízení se smaže i s klíčem, takže jeho
 * podpis neprojde. Podepisuje jen člověk: parťák ani systém zařízení nemají.
 */
final class DeviceSignatures implements SignatureVerifier
{
    private const string CURVE = 'prime256v1';

    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): bool
    {
        $decoded = base64_decode((string) $signature, true);
        if ($actor->kind !== ActorKind::Tradesman || $actor->id === null || $decoded === false || $decoded === '') {
            return false;
        }
        $message = $action->signedMessage($actor);

        foreach (self::keysOf($actor->id) as $key) {
            $public = self::publicKey($key);
            if ($public !== null && openssl_verify($message, $decoded, $public, OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Klíč v jednotném tvaru pro uložení, nebo `null`, když to není veřejný klíč P-256. */
    public static function normalizedKey(string $key): ?string
    {
        $der = base64_decode($key, true);
        $public = $der === false ? null : self::publicKey(base64_encode($der));
        $details = $public === null ? false : openssl_pkey_get_details($public);
        /** @var array{key: string}|false $details */

        return $details === false ? null : str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $details['key']);
    }

    /** @return list<string> */
    private static function keysOf(string $userId): array
    {
        /** @var list<string> */
        return UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)
            ->whereNotNull('signing_public_key')->pluck('signing_public_key')->all());
    }

    private static function publicKey(string $base64): ?OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($base64, 64, "\n")."-----END PUBLIC KEY-----\n");
        $details = $key === false ? false : openssl_pkey_get_details($key);
        /** @var array{ec?: array{curve_name?: string}}|false $details */

        return $key !== false && $details !== false && ($details['ec']['curve_name'] ?? null) === self::CURVE ? $key : null;
    }
}
