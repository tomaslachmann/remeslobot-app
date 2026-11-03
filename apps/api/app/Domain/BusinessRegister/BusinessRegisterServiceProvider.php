<?php

namespace App\Domain\BusinessRegister;

use App\Domain\BusinessRegister\Drivers\Ares\AresRegister;
use App\Domain\BusinessRegister\Drivers\BusinessRegisterDrivers;
use App\Domain\BusinessRegister\Drivers\Fake\FakeBusinessRegister;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Port registru firem: ovladač z registru podle `business_register.driver` (`ares`, v testech `fake`). */
final class BusinessRegisterServiceProvider extends ServiceProvider
{
    /** Ovladače registru firem se registrují pod tímto tagem. */
    public const string DRIVERS = 'business_register.drivers';

    public function register(): void
    {
        // Jedna instance: testy fake naplní a aplikace ho pak použije.
        $this->app->singleton(FakeBusinessRegister::class);
        $this->app->tag([AresRegister::class, FakeBusinessRegister::class], self::DRIVERS);
        BusinessRegisterDrivers::bind($this->app, self::DRIVERS);
        $this->app->singleton(BusinessRegister::class, function (Application $app): BusinessRegister {
            $driver = config('business_register.driver');

            return $app->make(BusinessRegisterDrivers::class)->get(is_string($driver) ? $driver : '');
        });
    }
}
