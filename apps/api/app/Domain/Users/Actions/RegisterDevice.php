<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Platform;
use Illuminate\Support\Facades\DB;

/**
 * Zaregistruje zařízení uživatele, nebo u vlastního změní platformu a push token.
 * Zařízení se stejným ID, které patří jinému uživateli, akce odmítne (`device_taken`)
 * a nic o něm neprozradí.
 */
final readonly class RegisterDevice implements UserAction
{
    /**
     * @param  bool  $setPushToken  false = push token nechat beze změny (přihlášení ho neposílá)
     */
    public function __construct(
        public string $deviceId,
        public string $platform,
        public ?string $pushToken = null,
        public bool $setPushToken = true,
    ) {}

    public function handle(ActionContext $context): array
    {
        $platform = (Platform::tryFrom($this->platform) ?? throw new Rejection('invalid_device', 'Neznámá platforma zařízení.'))->value;
        $userId = $context->actor->id ?? throw new \LogicException('Akce potřebuje uživatele.');
        $now = now();
        $changes = ['platform' => $platform, 'revoked_at' => null, 'updated_at' => $now];
        if ($this->setPushToken) {
            $changes['push_token'] = $this->pushToken;
        }
        if (DB::table('devices')->where('id', $this->deviceId)->update($changes) === 1) {
            return ['device_id' => $this->deviceId];
        }
        $inserted = DB::table('devices')->insertOrIgnore([
            'id' => $this->deviceId, 'user_id' => $userId, 'platform' => $platform,
            'push_token' => $this->setPushToken ? $this->pushToken : null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($inserted !== 1) {
            throw new Rejection('device_taken', 'Zařízení patří jinému uživateli.');
        }

        return ['device_id' => $this->deviceId];
    }
}
