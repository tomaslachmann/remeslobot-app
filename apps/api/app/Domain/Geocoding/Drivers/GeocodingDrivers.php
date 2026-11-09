<?php

namespace App\Domain\Geocoding\Drivers;

use App\Domain\Geocoding\Geocoding;
use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů geocodingu podle jména.
 *
 * @extends NamedRegistry<Geocoding>
 */
final class GeocodingDrivers extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Ovladač geocodingu';
    }

    protected function type(): string
    {
        return Geocoding::class;
    }
}
