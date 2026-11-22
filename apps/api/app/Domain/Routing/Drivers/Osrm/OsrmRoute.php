<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\DrivingRoute;

/**
 * Trasa mezi dvěma body službou OSRM `route`: `GET /route/v1/driving/{body}`. Výpadek i nečekaná
 * odpověď skončí jako {@see DrivingRoute::unavailable()}, ne výjimkou.
 */
final readonly class OsrmRoute
{
    public function __construct(private OsrmClient $client) {}

    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        $response = $this->client->get('route', [$from, $to], ['overview' => 'false', 'steps' => 'false']);
        if ($response === null) {
            return DrivingRoute::unavailable();
        }
        $route = match ($response->json('code')) {
            'Ok' => OsrmMeasure::route($response->json('routes.0.duration'), $response->json('routes.0.distance')),
            'NoSegment' => DrivingRoute::outsideCoverage(),
            'NoRoute' => DrivingRoute::noRoute(),
            default => null,
        };
        if ($route === null) {
            $this->client->logUnexpected($response);
        }

        return $route ?? DrivingRoute::unavailable();
    }
}
