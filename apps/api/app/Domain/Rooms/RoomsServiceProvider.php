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

        // Channels má vlastní konstruktor (křížová kontrola s druhy identifikátorů).
        $this->app->singleton(Channels::class, fn (Application $app) => new Channels($app->tagged(self::CHANNELS), $app->make(IdentifierTypes::class)));

        // Ne singleton: testy přidávají filtry pod tag a registr se má sestavit znovu.
        $this->app->bind(SenderScreens::class, fn (Application $app) => new SenderScreens($app->tagged(self::SENDER_SCREENS)));

        $this->app->tag([MessageReceived::class], EventsServiceProvider::TYPES);
    }
}
