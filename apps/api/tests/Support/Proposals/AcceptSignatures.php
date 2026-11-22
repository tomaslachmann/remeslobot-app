<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Actions\SigningDevice;

/**
 * Ověření podpisu zařízení v testech logiky návrhů: platný je jen podpis `valid`. Pamatuje si
 * podepsané zprávy, které ověřovalo. Skutečné ověření testuje `DeviceSignatureTableTest`.
 */
final class AcceptSignatures implements SignatureVerifier
{
    /** @var list<string> */
    public static array $messages = [];

    public const string DEVICE_ID = '019a0000-0000-7000-8000-000000000516';

    public function verify(Actor $actor, RequiresSignature $action, ?string $signature): ?SigningDevice
    {
        self::$messages[] = $action->signedMessage($actor);

        return $signature === 'valid' ? new SigningDevice(self::DEVICE_ID, hash('sha256', 'valid')) : null;
    }
}
