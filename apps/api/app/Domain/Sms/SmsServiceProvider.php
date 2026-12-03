<?php

namespace App\Domain\Sms;

use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Sms\Drivers\SmsDrivers;
use App\Domain\Sms\Drivers\Vonage\VonageSmsSender;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Port SMS: ovladač z registru podle `sms.driver` (`fake` nebo `vonage`). */
final class SmsServiceProvider extends ServiceProvider
{
    /** Ovladače SMS se registrují pod tímto tagem. */
    public const string DRIVERS = 'sms.drivers';

    public function register(): void
    {
        // Jedna instance: fake si pamatuje odeslané zprávy pro testy.
        $this->app->singleton(FakeSmsSender::class);
        $this->app->tag([FakeSmsSender::class, VonageSmsSender::class], self::DRIVERS);
        SmsDrivers::bind($this->app, self::DRIVERS);
        $this->app->singleton(SmsSender::class, function (Application $app): SmsSender {
            $driver = config('sms.driver');

            return $app->make(SmsDrivers::class)->get(is_string($driver) ? $driver : '');
        });
    }
}
