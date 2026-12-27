<?php

namespace App\Domain\Geocoding;

use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\Drivers\GeocodingDrivers;
use App\Domain\Geocoding\Drivers\GooglePlaces\CachedLocation;
use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\Drivers\GooglePlaces\PersonErasure\LocationsErasureStep;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Port geocodingu: ovladač z registru podle `geocoding.driver`, úklid prošlých poloh a jejich smazání při výmazu člověka. */
final class GeocodingServiceProvider extends ServiceProvider
{
    /** Ovladače geocodingu se registrují pod tímto tagem. */
    public const string DRIVERS = 'geocoding.drivers';

    public function register(): void
    {
        // Jedna instance: testy fake naplní a aplikace ho pak použije.
        $this->app->singleton(FakeGeocoding::class);
        $this->app->tag([GooglePlacesGeocoding::class, FakeGeocoding::class], self::DRIVERS);
        GeocodingDrivers::bind($this->app, self::DRIVERS);
        $this->app->tag([LocationsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->singleton(Geocoding::class, function (Application $app): Geocoding {
            $driver = config('geocoding.driver');

            return $app->make(GeocodingDrivers::class)->get(is_string($driver) ? $driver : '');
        });
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Každou hodinu, aby poloha zmizela nejvýš hodinu po konci lhůty.
            $schedule->command('model:prune', ['--model' => [CachedLocation::class]])->hourlyAt(25);
        });
    }
}
