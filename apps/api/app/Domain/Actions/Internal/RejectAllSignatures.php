<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\SignatureVerifier;

/**
 * Dokud neexistuje ověření podpisu zařízení (#50), žádná akce s podpisem neprojde.
 */
final class RejectAllSignatures implements SignatureVerifier
{
    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): bool
    {
        return false;
    }
}
