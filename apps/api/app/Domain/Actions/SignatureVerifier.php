<?php

namespace App\Domain\Actions;

/**
 * Ověří podpis zařízení aktéra nad {@see RequiresSignature::signedMessage()} (#275).
 */
interface SignatureVerifier
{
    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): bool;
}
