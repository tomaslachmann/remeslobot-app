<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

/** Odhlášení: zneplatní token a smaže push token jeho zařízení, aby na něj nechodila oznámení. */
final readonly class RevokeAccessToken implements UserAction
{
    public function __construct(public string $tokenHash) {}

    public function handle(ActionContext $context): array
    {
        $now = now();
        $deviceId = DB::table('access_tokens')->where('token_hash', $this->tokenHash)->whereNull('revoked_at')->value('device_id');
        if (! is_string($deviceId)) {
            return ['revoked' => false];
        }
        DB::table('access_tokens')->where('token_hash', $this->tokenHash)->update(['revoked_at' => $now, 'updated_at' => $now]);
        DB::table('devices')->where('id', $deviceId)->update(['push_token' => null, 'updated_at' => $now]);

        return ['revoked' => true];
    }
}
