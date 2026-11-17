<?php

namespace App\Domain\Push;

use App\Domain\Push\Gateways\Apns\ApnsGateway;
use App\Domain\Push\Gateways\Fcm\FcmGateway;
use App\Domain\Push\Gateways\PushGateways;
use Illuminate\Support\ServiceProvider;

/** Modul push oznámení: brány platforem jako moduly v registru. Nová platforma = nový modul a registrace tady. */
final class PushServiceProvider extends ServiceProvider
{
    /** Brány push ({@see PushGateway}). */
    public const string GATEWAYS = 'push.gateways';

    public function register(): void
    {
        $this->app->tag([ApnsGateway::class, FcmGateway::class], self::GATEWAYS);
        PushGateways::bind($this->app, self::GATEWAYS);
    }
}
