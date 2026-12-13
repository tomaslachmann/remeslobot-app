<?php

namespace App\Domain\Email;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\EmailDrivers;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Port e-mailu (#244): ovladač z registru podle `email.driver` (zatím jen `fake`). */
final class EmailServiceProvider extends ServiceProvider
{
    /** Ovladače e-mailu se registrují pod tímto tagem. */
    public const string DRIVERS = 'email.drivers';

    public function register(): void
    {
        // Jedna instance: fake si pamatuje odeslané e-maily pro testy.
        $this->app->singleton(FakeEmailSender::class);
        $this->app->tag([FakeEmailSender::class], self::DRIVERS);
        EmailDrivers::bind($this->app, self::DRIVERS);
        $this->app->singleton(EmailDriver::class, function (Application $app): EmailDriver {
            $driver = config('email.driver');

            return $app->make(EmailDrivers::class)->get(is_string($driver) ? $driver : '');
        });
    }
}
