<?php

namespace App\Domain\Users\Signatures;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Actions\SigningDevice;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use OpenSSLAsymmetricKey;

/**
 * Podpis zařízení (#275, research 04 §2b): ECDSA na křivce P-256 se SHA-256, jediná kombinace,
 * kterou nativně umí Secure Enclave i Android Keystore. Veřejný klíč je base64 SubjectPublicKeyInfo
 * (DER) s nekomprimovaným bodem, přesně 91 bajtů s pevnou předponou, podpis base64 DER (X9.62).
 * Vektory pro telefon jsou v `packages/contracts/signatures/device-signature.json`.
 *
 * Platí klíč kteréhokoli zařízení uživatele. Odhlášené zařízení se smaže i s klíčem, takže jeho
 * podpis neprojde. Podepisuje jen člověk, řemeslník ve firmě nebo uživatel ve vlastní akci účtu
 * (odhlášení cizího zařízení, #515): parťák ani systém zařízení nemají. Ověření vrací zařízení,
 * jehož klíč podpis ověřil, a otisk toho klíče ({@see SigningDevice}, #516).
 */
final class DeviceSignatures implements SignatureVerifier
{
    /** `spki_prefix` z vektorů a značka nekomprimovaného bodu; za nimi je 64 bajtů souřadnic. */
    private const string SPKI_PREFIX = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00\x04";

    private const int KEY_BYTES = 91;

    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): ?SigningDevice
    {
        $decoded = base64_decode((string) $signature, true);
        if (! in_array($actor->kind, [ActorKind::Tradesman, ActorKind::User], true) || $actor->id === null || $decoded === false || $decoded === '') {
            return null;
        }
        $message = $action->signedMessage($actor);

        foreach (self::keysOf($actor->id) as $deviceId => $key) {
            $public = self::publicKey($key);
            if ($public !== null && openssl_verify($message, $decoded, $public, OPENSSL_ALGO_SHA256) === 1) {
                return new SigningDevice($deviceId, self::fingerprint($key));
            }
        }

        return null;
    }

    /** Otisk uloženého klíče, který právě ověřil podpis: SHA-256 (malá hex) jeho bajtů DER. */
    private static function fingerprint(string $key): string
    {
        return hash('sha256', (string) base64_decode($key, true));
    }

    /**
     * Klíč v jednotném tvaru pro uložení, nebo `null`. Tvar je pevný: projde jen nekomprimovaný bod
     * na křivce P-256, ne komprimovaný ani hybridní bod, explicitní parametry křivky nebo smetí na konci.
     */
    public static function normalizedKey(string $key): ?string
    {
        $der = base64_decode($key, true);
        if ($der === false || strlen($der) !== self::KEY_BYTES || ! str_starts_with($der, self::SPKI_PREFIX)) {
            return null;
        }
        $canonical = base64_encode($der);

        return self::publicKey($canonical) === null ? null : $canonical;
    }

    /** @return array<string, string> klíč podle ID zařízení */
    private static function keysOf(string $userId): array
    {
        /** @var array<string, string> */
        return UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)
            ->whereNotNull('signing_public_key')->orderBy('id')->pluck('signing_public_key', 'id')->all());
    }

    private static function publicKey(string $base64): ?OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($base64, 64, "\n")."-----END PUBLIC KEY-----\n");

        return $key === false ? null : $key;
    }
}
