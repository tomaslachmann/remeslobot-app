<?php

namespace App\Domain\Proposals;

/**
 * Podpis odpovědi klíčem zařízení (datový model §2 `devices.signing_public_key`): telefon
 * podepíše zprávu {@see ProposalSignature} s otiskem obsahu návrhu, který řemeslník viděl.
 * Ověřuje ho `SignatureVerifier` (`DeviceSignatures`, #275) v `Actions::run`.
 */
final readonly class DeviceSignature
{
    public function __construct(
        public string $payloadHash,
        public string $signature,
    ) {}
}
