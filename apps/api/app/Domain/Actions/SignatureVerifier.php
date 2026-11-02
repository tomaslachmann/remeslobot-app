<?php

namespace App\Domain\Actions;

/**
 * Ověří podpis zařízení aktéra nad {@see RequiresSignature::signedMessage()} (#50).
 */
interface SignatureVerifier
{
    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): bool;
}
