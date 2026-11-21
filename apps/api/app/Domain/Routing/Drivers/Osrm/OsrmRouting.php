<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\RoutingEngine;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRouteMatrix;

/**
 * Vlastní OSRM s mapou ČR: trasa mezi dvěma body službou `route` ({@see OsrmRoute}), matice
 * službou `table` ({@see OsrmTable}).
 */
final readonly class OsrmRouting implements RoutingEngine
{
    public function __construct(private OsrmRoute $route, private OsrmTable $table) {}

    public function name(): string
    {
        return 'osrm';
    }

    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        return $this->route->between($from, $to);
    }

    public function matrix(array $from, array $to): DrivingRouteMatrix
    {
        return $this->table->matrix($from, $to);
    }
}
