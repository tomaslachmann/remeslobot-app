<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\RoutingEngine;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRouteMatrix;
use Illuminate\Http\Client\Response;

/**
 * Vlastní OSRM s mapou ČR: trasa mezi dvěma body službou `route`, matice službou `table`
 * ({@see OsrmTable}). Výpadek i nečekaná odpověď skončí jako {@see DrivingRoute::unavailable()},
 * ne výjimkou.
 */
final readonly class OsrmRouting implements RoutingEngine
{
    public function __construct(private OsrmClient $client, private OsrmTable $table) {}

    public function name(): string
    {
        return 'osrm';
    }

    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        $response = $this->client->get('route', [$from, $to], ['overview' => 'false', 'steps' => 'false']);
        if ($response === null) {
            return DrivingRoute::unavailable();
        }

        return match ($response->json('code')) {
            'Ok' => self::route($response) ?? $this->unexpected($response),
            'NoSegment' => DrivingRoute::outsideCoverage(),
            'NoRoute' => DrivingRoute::noRoute(),
            default => $this->unexpected($response),
        };
    }

    public function matrix(array $from, array $to): DrivingRouteMatrix
    {
        // Bod bez silnice v dosahu pozná trasa z bodu do něj samého.
        return $this->table->matrix($from, $to, fn (GeoPoint $point) => $this->between($point, $point)->status);
    }

    private static function route(Response $response): ?DrivingRoute
    {
        $duration = $response->json('routes.0.duration');
        $distance = $response->json('routes.0.distance');

        return OsrmClient::isLength($duration) && OsrmClient::isLength($distance)
            ? DrivingRoute::found((int) round($duration), (int) round($distance))
            : null;
    }

    private function unexpected(Response $response): DrivingRoute
    {
        $this->client->logUnexpected($response);

        return DrivingRoute::unavailable();
    }
}
