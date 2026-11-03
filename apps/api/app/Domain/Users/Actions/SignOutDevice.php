<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

/**
 * Odhlášení zařízení: smaže všechny jeho tokeny i zařízení samotné (s push tokenem). Zařízení
 * se tím uvolní a na stejném telefonu se může přihlásit kdokoli další. Stejně se smaže
 * zařízení, jehož token vypršel nečinností (rozhodnutí zakladatele v #13, prodej telefonu).
 */
final readonly class SignOutDevice implements UserAction
{
    public function __construct(public string $deviceId) {}

    public function handle(ActionContext $context): array
    {
        DB::table('access_tokens')->where('device_id', $this->deviceId)->delete();

        return ['signed_out' => DB::table('devices')->where('id', $this->deviceId)->delete() === 1];
    }
}
