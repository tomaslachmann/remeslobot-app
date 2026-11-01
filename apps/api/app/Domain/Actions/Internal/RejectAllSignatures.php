<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;

/**
 * Dokud neexistuje ověření podpisu zařízení (#50), žádná akce s podpisem neprojde.
 */
final class RejectAllSignatures implements SignatureVerifier
{
    public function verify(Actor $actor, Action $action, ?string $signature): bool
    {
        return false;
    }
}
