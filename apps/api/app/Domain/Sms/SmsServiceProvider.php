<?php

namespace App\Domain\Sms;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Sms\Drivers\SmsDriver;
use App\Domain\Sms\Drivers\SmsDrivers;
use App\Domain\Sms\Drivers\Vonage\VonageSmsSender;
use App\Domain\Sms\Usage\SmsUsageCommand;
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
        $this->app->singleton(SmsSender::class, fn (Application $app): SmsSender => self::driver($app));
        // Zdroj čísel parťáka nese vybraný ovladač (falešný smyšlená čísla, Vonage konfiguraci), ne větvení podle jména.
        $this->app->bind(AssistantNumbers::class, function (Application $app): AssistantNumbers {
            $numbers = $app->make(self::driver($app)->assistantNumbers());
            assert($numbers instanceof AssistantNumbers);

            return $numbers;
        });
        if ($this->app->runningInConsole()) {
            $this->commands([SmsUsageCommand::class]);
        }
    }

    private static function driver(Application $app): SmsDriver
    {
        $driver = config('sms.driver');

        return $app->make(SmsDrivers::class)->get(is_string($driver) ? $driver : '');
    }
}
