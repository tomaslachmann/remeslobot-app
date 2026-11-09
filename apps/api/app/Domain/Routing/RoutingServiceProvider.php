<?php

namespace App\Domain\Routing;

use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\Drivers\Osrm\OsrmRouting;
use App\Domain\Routing\Drivers\RoutingEngine;
use App\Domain\Routing\Drivers\RoutingEngines;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Port tras: ovladač z registru podle `routing.driver` (`osrm`, v testech `fake`). */
final class RoutingServiceProvider extends ServiceProvider
{
    /** Ovladače tras se registrují pod tímto tagem. */
    public const string DRIVERS = 'routing.drivers';

    public function register(): void
    {
        // Jedna instance: testy fake naplní a aplikace ho pak použije.
        $this->app->singleton(FakeRouting::class);
        $this->app->tag([OsrmRouting::class, FakeRouting::class], self::DRIVERS);
        RoutingEngines::bind($this->app, self::DRIVERS);
        $this->app->singleton(RoutingEngine::class, function (Application $app): RoutingEngine {
            $driver = config('routing.driver');

            return $app->make(RoutingEngines::class)->get(is_string($driver) ? $driver : '');
        });
    }
}
