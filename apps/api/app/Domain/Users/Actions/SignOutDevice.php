<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use App\Domain\Push\NextStop\EndNextStop;
use App\Domain\Push\NextStop\NextStop;
use App\Domain\Users\Devices\DeviceSignedOut;
use Illuminate\Support\Facades\DB;

/**
 * Odhlášení zařízení: smaže všechny jeho tokeny i zařízení samotné (s push tokenem). Zařízení
 * se tím uvolní a na stejném telefonu se může přihlásit kdokoli další. Stejně se smaže
 * zařízení, jehož token vypršel nečinností (rozhodnutí zakladatele v #13, prodej telefonu).
 * Smazané zařízení po commitu ohlásí {@see DeviceSignedOut} (#1633: stažení karet, které ho chtěly odhlásit)
 * a z jeho zamčené obrazovky zmizí další zastávka ({@see EndNextStop}, #495).
 */
final readonly class SignOutDevice implements UserAction
{
    public function __construct(public string $deviceId) {}

    public function handle(ActionContext $context): array
    {
        $device = DB::table('devices')->where('id', $this->deviceId)->lockForUpdate()->first(['platform', ...NextStop::DEVICE_COLUMNS]);
        DB::table('access_tokens')->where('device_id', $this->deviceId)->delete();
        $signedOut = DB::table('devices')->where('id', $this->deviceId)->delete() === 1;
        if ($signedOut) {
            event(new DeviceSignedOut((string) $context->actor->id, $this->deviceId));
        }
        if ($signedOut && $device !== null && is_string($device->platform) && ($device->next_stop_sent !== null || $device->live_activity_started_at !== null)) {
            EndNextStop::dispatch($device->platform, NextStop::device($device))->afterCommit();
        }

        return ['signed_out' => $signedOut];
    }
}
