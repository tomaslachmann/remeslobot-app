<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;

/**
 * Ověření podpisu zařízení v testu (#50 ho teprve zavede): platný je jen podpis `valid`.
 */
final class AcceptSignatures implements SignatureVerifier
{
    public function verify(Actor $actor, Action $action, ?string $signature): bool
    {
        return $signature === 'valid';
    }
}
