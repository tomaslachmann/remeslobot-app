<?php

namespace App\Domain\Push;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Users\Platform;
use App\Support\Registry\Named;

/**
 * Port push oznámení: odeslání jedné zprávy na jedno zařízení jedné platformy. Každá platforma je
 * modul v podsložce (`Apns`, `Fcm`) registrovaný pod {@see PushServiceProvider::GATEWAYS} se jménem
 * platformy zařízení ({@see Platform}). Jádro se podle platformy nevětví.
 *
 * @phpstan-import-type NextStopDevice from NextStop
 */
interface PushGateway extends Named
{
    /** Má klíče poskytovatele? Bez nich se nic neposílá a opakovat nemá smysl. */
    public function configured(): bool;

    /** Nikdy nevyhodí výjimku kvůli poskytovateli: výpadek je {@see PushResult::Failed}. */
    public function send(PushMessage $message, string $token): PushResult;

    /**
     * Srovná zařízení s další zastávkou (#495); `null` zastávka = na telefonu žádná být nemá. Když není co nebo kam
     * poslat, nebo odeslání selhalo, nevrací nic a příště se zkusí znovu. `push_token` = `null` ve výsledku znamená, že
     * ho poskytovatel odmítl.
     *
     * @param  NextStopDevice  $device
     * @return array<string, string|null>|null sloupce zařízení k zápisu
     */
    public function nextStop(array $device, ?NextStop $stop): ?array;

    /** Jde další zastávka na token oznámení, takže smí jen za firmu, kde má člen přístup `notifications`? */
    public function nextStopNeedsNotifications(): bool;
}
