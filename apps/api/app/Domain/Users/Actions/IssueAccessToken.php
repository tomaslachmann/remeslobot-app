<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Devices\OwnDevices;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Support\Facades\DB;

/**
 * Vydá přístupový token pro zařízení uživatele. Zařízení zaregistruje a jeho dřívější tokeny
 * smaže: na jednom zařízení platí jen poslední přihlášení.
 * Ukládá se jen otisk tokenu. Výsledek říká, zda přibylo nové zařízení vedle jiných zařízení
 * uživatele (`announce`, #515): o tom se ostatní zařízení dozvědí; první zařízení ani nové
 * přihlášení na známém zařízení se neoznamují.
 */
final readonly class IssueAccessToken implements UserAction
{
    public function __construct(
        public string $tokenId,
        public string $deviceId,
        public string $platform,
        public string $tokenHash,
    ) {}

    /** @throws SignInRejected */
    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->id ?? throw new \LogicException('Akce potřebuje uživatele.');
        OwnDevices::lock($userId);
        $known = DB::table('devices')->where('id', $this->deviceId)->exists();
        (new RegisterDevice($this->deviceId, $this->platform, setPushToken: false))->handle($context);
        $now = now();
        // Dřívější tokeny zařízení se smažou, nehromadí se.
        DB::table('access_tokens')->where('device_id', $this->deviceId)->delete();
        DB::table('access_tokens')->insert([
            'id' => $this->tokenId, 'user_id' => $userId, 'device_id' => $this->deviceId,
            'token_hash' => $this->tokenHash, 'last_used_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $others = DB::table('devices')->where('user_id', $userId)->where('id', '!=', $this->deviceId)->exists();

        return ['token_id' => $this->tokenId, 'announce' => ! $known && $others];
    }
}
