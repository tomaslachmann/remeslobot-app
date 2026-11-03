<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

/**
 * Odhlášení tokenem: smaže všechny tokeny jeho zařízení i zařízení samotné (s push tokenem).
 * Zařízení se tím uvolní a na stejném telefonu se může přihlásit kdokoli další.
 */
final readonly class SignOutDevice implements UserAction
{
    public function __construct(public string $tokenHash) {}

    public function handle(ActionContext $context): array
    {
        $deviceId = DB::table('access_tokens')->where('token_hash', $this->tokenHash)->whereNull('revoked_at')->value('device_id');
        if (! is_string($deviceId)) {
            return ['signed_out' => false];
        }
        DB::table('access_tokens')->where('device_id', $deviceId)->delete();
        DB::table('devices')->where('id', $deviceId)->delete();

        return ['signed_out' => true];
    }
}
