<?php

namespace App\Domain\Rooms;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Email\EmailChannel;
use App\Domain\Rooms\Channels\Phone\PhoneChannel;
use App\Domain\Rooms\Channels\Share\ShareChannel;
use App\Domain\Rooms\Channels\Sms\SmsChannel;
use App\Domain\Rooms\Channels\Storefront\StorefrontChannel;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Screening\SenderScreen;
use App\Domain\Rooms\Screening\SenderScreens;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul místností: kanály, filtry odesílatelů a typy událostí.
 */
final class RoomsServiceProvider extends ServiceProvider
{
    /** Kanály ({@see Channel}) se registrují pod tímto tagem. */
    public const string CHANNELS = 'rooms.channels';

    /**
     * Filtry odesílatelů ({@see SenderScreen}) se registrují pod tímto tagem v modulu,
     * kterému patří. Zatím žádný: soukromé kontakty a čísla řemeslníka a jeho lidí přidá #44.
     */
    public const string SENDER_SCREENS = 'rooms.sender_screens';

    public function register(): void
    {
        $this->app->tag([StorefrontChannel::class, SmsChannel::class, EmailChannel::class, PhoneChannel::class, ShareChannel::class], self::CHANNELS);

        $this->app->singleton(Channels::class, function (Application $app): Channels {
            /** @var iterable<Channel> $channels */
            $channels = $app->tagged(self::CHANNELS);

            return new Channels($channels, $app->make(IdentifierTypes::class));
        });

        $this->app->bind(SenderScreens::class, function (Application $app): SenderScreens {
            /** @var iterable<SenderScreen> $screens */
            $screens = $app->tagged(self::SENDER_SCREENS);

            return new SenderScreens($screens);
        });

        $this->app->tag([MessageReceived::class], EventsServiceProvider::TYPES);
    }
}
