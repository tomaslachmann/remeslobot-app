<?php

namespace App\Domain\Actions;

/**
 * Zařízení, jehož klíč podpis ověřil (#516). Otisk klíče je SHA-256 (malá hex) veřejného klíče
 * ve tvaru SubjectPublicKeyInfo (DER). Odhlášené zařízení se maže i s klíčem, proto si akce, která
 * má jít později doložit, obojí uloží k sobě a na `devices` neodkazuje.
 */
final readonly class SigningDevice
{
    public function __construct(
        public string $deviceId,
        public string $keyFingerprint,
    ) {}
}
