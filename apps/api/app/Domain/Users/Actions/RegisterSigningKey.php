<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Signatures\DeviceSignatures;
use Illuminate\Support\Facades\DB;

/**
 * Zaregistruje zařízení ({@see RegisterDevice}) a jeho veřejný klíč pro podpis peněžních akcí
 * ({@see DeviceSignatures}, #275). Klíč se zapisuje jednou: jinak by ukradený token vyměnil klíč
 * a podepsal peníze sám. Tentýž klíč znovu nic nezmění, jiný je `signing_key_exists`. Nový klíč
 * dostane zařízení až po odhlášení, které ho smaže, a novém přihlášení.
 */
final readonly class RegisterSigningKey implements UserAction
{
    /** Zařízení už má jiný klíč; aplikace podle kódu jedná, kontrakt ho vypíše v `RejectionCode` (#1979). */
    public const string KEY_EXISTS = 'signing_key_exists';

    public function __construct(
        public string $deviceId,
        public string $platform,
        public ?string $pushToken,
        public string $publicKey,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $key = DeviceSignatures::normalizedKey($this->publicKey)
            ?? throw new Rejection('invalid_signing_key', 'Potvrzování v tomhle telefonu se nepodařilo nastavit.');
        $result = (new RegisterDevice($this->deviceId, $this->platform, $this->pushToken))->handle($context);
        $device = DB::table('devices')->where('id', $this->deviceId);
        $written = (clone $device)->whereNull('signing_public_key')->update(['signing_public_key' => $key, 'key_created_at' => now()]);

        if ($written === 0 && $device->value('signing_public_key') !== $key) {
            throw new Rejection(self::KEY_EXISTS, 'Potvrzování už je v tomhle telefonu nastavené. Znovu se nastaví po odhlášení a přihlášení.');
        }

        return $result;
    }
}
