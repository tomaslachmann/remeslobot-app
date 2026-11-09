<?php

namespace App\Domain\Geocoding\Drivers;

use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů geocodingu podle jména.
 *
 * @extends NamedRegistry<GeocodingDriver>
 */
final class GeocodingDrivers extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Ovladač geocodingu';
    }

    protected function type(): string
    {
        return GeocodingDriver::class;
    }
}
