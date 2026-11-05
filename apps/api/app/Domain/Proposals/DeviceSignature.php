<?php

namespace App\Domain\Proposals;

/**
 * Podpis odpovědi klíčem zařízení (datový model §2 `devices.signing_public_key`): telefon
 * podepíše otisk obsahu návrhu, který řemeslník viděl. Ověřuje ho `SignatureVerifier`
 * v `Actions::run`; do #50 neprojde žádný.
 */
final readonly class DeviceSignature
{
    public function __construct(
        public string $payloadHash,
        public string $signature,
    ) {}
}
