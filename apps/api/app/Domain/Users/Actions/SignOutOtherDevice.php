<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Devices\OwnDevices;
use App\Support\Json\CanonicalJson;

/**
 * Odhlášení jiného zařízení uživatele (#515, zakladatel 5. 11. 2026 v #275: „Oznámit a nechat zrušit“),
 * typicky ztraceného telefonu: smaže jeho tokeny i zařízení s podpisovým klíčem stejně jako
 * {@see SignOutDevice}. Jde o identitu, proto vždy s podpisem zařízení, ze kterého uživatel odhlašuje
 * (rozhodnutí orchestrátora v ticketu). Zařízení, ze kterého požadavek přišel, se touto cestou neodhlašuje
 * (`current_device`): to je obyčejné odhlášení `DELETE /auth/token`.
 *
 * Podpis váže uživatele, zařízení a jeho poslední přihlášení (`signed_in_at` ze seznamu zařízení, na sekundy,
 * {@see OwnDevices}): po novém přihlášení na zařízení (i se stejným ID, i bez odhlášení) starý podpis neplatí.
 * Podepsat smí klíč kteréhokoli zařízení uživatele, i odhlašovaného. Zařízení, které už není (odhlášené, cizí)
 * nebo se mezitím přihlásilo znovu, nic nemění a výsledek je `signed_out: false`.
 */
final readonly class SignOutOtherDevice implements RequiresSignature, UserAction
{
    /** Odhlašuje se zařízení, ze kterého požadavek přišel. */
    public const string CURRENT_DEVICE = 'current_device';

    public function __construct(public string $deviceId, public string $signedInAt, public ?string $currentDeviceId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($this->deviceId === $this->currentDeviceId) {
            throw new Rejection(self::CURRENT_DEVICE, 'Tohle zařízení se odhlašuje obyčejným odhlášením.');
        }
        if (OwnDevices::signedInAt($this->deviceId) !== $this->signedInAt) {
            return ['signed_out' => false];
        }

        return (new SignOutDevice($this->deviceId))->handle($context);
    }

    public function signedMessage(Actor $actor): string
    {
        return CanonicalJson::encode([
            'action' => 'sign_out_device',
            'user_id' => strtolower($actor->id ?? ''),
            'device_id' => strtolower($this->deviceId),
            'signed_in_at' => $this->signedInAt,
        ]);
    }
}
