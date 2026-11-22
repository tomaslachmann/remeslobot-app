<?php

namespace App\Domain\Actions;

/**
 * Ověří podpis zařízení aktéra nad {@see RequiresSignature::signedMessage()} (#275) a vrátí zařízení,
 * jehož klíč ho ověřil (#516); `null`, když podpis neplatí.
 */
interface SignatureVerifier
{
    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): ?SigningDevice;
}
