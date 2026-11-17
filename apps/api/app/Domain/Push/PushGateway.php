<?php

namespace App\Domain\Push;

use App\Domain\Users\Platform;
use App\Support\Registry\Named;

/**
 * Port push oznámení: odeslání jedné zprávy na jedno zařízení jedné platformy. Každá platforma je
 * modul v podsložce (`Apns`, `Fcm`) registrovaný pod {@see PushServiceProvider::GATEWAYS} se jménem
 * platformy zařízení ({@see Platform}). Jádro se podle platformy nevětví.
 */
interface PushGateway extends Named
{
    /** Nikdy nevyhodí výjimku kvůli poskytovateli: výpadek je {@see PushResult::Failed}. */
    public function send(PushMessage $message, string $token): PushResult;
}
