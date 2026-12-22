<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Platform;
use App\Domain\Users\SignIn\SignInRejected;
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
     * @param  string|null  $replacesToken  změna jen tehdy, když zařízení má pořád tento token (jedním podmíněným
     *                                      zápisem): tak se smaže token, který poskytovatel push odmítl, a nový
     *                                      token zaregistrovaný mezitím se nepřepíše. Zařízení nezakládá.
     * @param  array{live_activity_token?: string|null, live_activity_start_token?: string|null}  $liveActivity  tokeny živé aktivity iPhonu; chybějící klíč token nemění (#495)
     */
    public function __construct(
        public string $deviceId,
        public string $platform,
        public ?string $pushToken = null,
        public bool $setPushToken = true,
        public ?string $replacesToken = null,
        public array $liveActivity = [],
    ) {}

    /** @throws SignInRejected */
    public function handle(ActionContext $context): array
    {
        $platform = (Platform::tryFrom($this->platform) ?? throw SignInRejected::invalidDevice())->value;
        $userId = $context->actor->id ?? throw new \LogicException('Akce potřebuje uživatele.');
        $now = now();
        $changes = ['platform' => $platform, 'updated_at' => $now];
        $current = DB::table('devices')->where('id', $this->deviceId)->first(['push_token', 'live_activity_started_at']);
        if ($this->setPushToken) {
            $changes['push_token'] = $this->pushToken;
            if ($current?->push_token !== $this->pushToken) {
                // Nový token = třeba přeinstalovaná aplikace, která další zastávku nemá: pošle se znovu (#495).
                $changes['next_stop_sent'] = null;
            }
        }
        $changes = [...$changes, ...$this->liveActivity];
        if (($this->liveActivity['live_activity_token'] ?? null) !== null) {
            // Aktivita běží od prvního tokenu. `null` z aplikace (zavřená, nebo token teprve přijde) začátek nemaže:
            // jinak by ji server do minuty spustil znovu.
            $changes['live_activity_started_at'] = $current->live_activity_started_at ?? $now;
        }
        if ($this->replacesToken !== null) {
            DB::table('devices')->where('id', $this->deviceId)->where('push_token', $this->replacesToken)->update($changes);

            return ['device_id' => $this->deviceId];
        }
        if (DB::table('devices')->where('id', $this->deviceId)->update($changes) === 1) {
            return ['device_id' => $this->deviceId];
        }
        $inserted = DB::table('devices')->insertOrIgnore([
            ...$changes, 'id' => $this->deviceId, 'user_id' => $userId,
            'push_token' => $this->setPushToken ? $this->pushToken : null, 'created_at' => $now,
        ]);
        if ($inserted !== 1) {
            throw SignInRejected::deviceTaken();
        }

        return ['device_id' => $this->deviceId];
    }
}
