<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\SignatureVerifier;

/**
 * Ověření podpisu zařízení v testu (#50 ho teprve zavede): platný je jen podpis `valid`.
 * Pamatuje si podepsané zprávy, které ověřovalo.
 */
final class AcceptSignatures implements SignatureVerifier
{
    /** @var list<string> */
    public static array $messages = [];

    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): bool
    {
        self::$messages[] = $action->signedMessage($actor);

        return $signature === 'valid';
    }
}
