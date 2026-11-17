<?php

namespace App\Domain\Push;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Users\Actions\RegisterDevice;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;

/**
 * Odeslání oznámení na všechna zařízení uživatele, která mají push token, branou podle platformy
 * zařízení. Zařízení čte pod uživatelskou RLS; samotné odeslání běží mimo transakci. Token, který
 * poskytovatel odmítl jako neplatný, se vymaže stejnou akcí, kterou ho aplikace nastavuje
 * ({@see RegisterDevice}), a jen když zařízení mezitím nedostalo nový.
 */
final readonly class PushDevices
{
    public function __construct(private PushGateways $gateways, private Actions $actions) {}

    /**
     * @return array<string, PushResult> výsledek podle ID zařízení
     */
    public function send(string $userId, PushMessage $message): array
    {
        $devices = UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)
            ->whereNotNull('push_token')->orderBy('id')->get(['id', 'platform', 'push_token'])->all());

        $results = [];
        foreach ($devices as $device) {
            /** @var object{id: string, platform: string, push_token: string} $device */
            $result = $this->gateways->get($device->platform)->send($message, $device->push_token);
            $results[$device->id] = $result;
            if ($result === PushResult::InvalidToken) {
                $this->forget($userId, $device->id, $device->platform, $device->push_token);
            }
        }

        return $results;
    }

    private function forget(string $userId, string $deviceId, string $platform, string $token): void
    {
        $current = UserContext::run($userId, fn () => DB::table('devices')->where('id', $deviceId)->value('push_token'));
        if ($current !== $token) {
            return;
        }
        $this->actions->run(Actor::user($userId), new RegisterDevice($deviceId, $platform, null), 'push-invalid:'.$deviceId.':'.hash('sha256', $token));
    }
}
