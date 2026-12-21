<?php

namespace App\Domain\Users\Devices;

use App\Domain\Users\Actions\SignOutDevice;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Zařízení uživatele se odhlásilo, ať jakoukoli cestou: z Účtu, kartou přes Báru, obyčejným odhlášením nebo vypršením
 * tokenu (všechny mažou zařízení jednou akcí {@see SignOutDevice}). Zařízení patří uživateli, ne firmě, takže do logu
 * událostí firmy (ADR 0038) nepatří; co na odhlášení navazuje ve firmách uživatele, si posluchač projde sám, stejně jako
 * oznámení o novém zařízení ({@see AnnounceNewDevice}). Vydá se až po commitu odhlášení, odhlášení vrácené rollbackem nic
 * nevyvolá.
 */
final readonly class DeviceSignedOut implements ShouldDispatchAfterCommit
{
    public function __construct(public string $userId, public string $deviceId) {}
}
