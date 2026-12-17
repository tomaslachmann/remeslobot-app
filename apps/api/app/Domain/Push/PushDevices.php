<?php

namespace App\Domain\Push;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Users\Actions\RegisterDevice;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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
     * @param  string|null  $except  zařízení, které oznámení nedostane (to, o kterém oznámení je, #515)
     * @return array<string, PushResult> výsledek podle ID zařízení
     */
    public function send(string $userId, PushMessage $message, ?string $except = null): array
    {
        $devices = UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)
            ->whereNotNull('push_token')->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->orderBy('id')->get(['id', 'platform', 'push_token'])->all());

        $results = [];
        foreach ($devices as $device) {
            /** @var object{id: string, platform: string, push_token: string} $device */
            try {
                $result = $this->gateways->get($device->platform)->send($message, $device->push_token);
                if ($result === PushResult::InvalidToken) {
                    $this->forget($userId, $device->id, $device->platform, $device->push_token);
                }
            } catch (Throwable $e) {
                // Jedno zařízení nesmí zastavit ostatní; token zůstává, zpráva se nezapisuje (obsahuje osobní údaje).
                Log::warning('Odeslání push na zařízení selhalo.', ['device_id' => $device->id, 'exception' => $e::class]);
                $result = PushResult::Failed;
            }
            $results[$device->id] = $result;
        }

        return $results;
    }

    /**
     * Smaže odmítnutý token jedním podmíněným zápisem: nový token zaregistrovaný mezitím zůstane. Bez
     * idempotenčního klíče: zápis je podmíněný tokenem, takže opakování je neškodné a znovu zaregistrovaný
     * a znovu odmítnutý token se smaže znovu.
     */
    private function forget(string $userId, string $deviceId, string $platform, string $token): void
    {
        $this->actions->run(Actor::user($userId), new RegisterDevice($deviceId, $platform, null, replacesToken: $token));
    }
}
