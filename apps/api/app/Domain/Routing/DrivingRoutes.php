<?php

namespace App\Domain\Routing;

/**
 * Doba jízdy a vzdálenost mezi dvěma polohami. Trasy umíme jen v ČR, proto bod mimo její obálku
 * ke službě vůbec nejde.
 *
 * Obálka je obdélník, takže do ní padne i kus Saska, Bavorska nebo Slovenska; takový bod odmítne
 * až adaptér, protože v mapě ČR k němu není blízko silnice.
 */
final readonly class DrivingRoutes
{
    private const float MIN_LATITUDE = 48.50;

    private const float MAX_LATITUDE = 51.10;

    private const float MIN_LONGITUDE = 12.00;

    private const float MAX_LONGITUDE = 19.00;

    public function __construct(private RoutingEngine $engine) {}

    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        return self::withinEnvelope($from) && self::withinEnvelope($to)
            ? $this->engine->between($from, $to)
            : DrivingRoute::outsideCoverage();
    }

    /** Podmínka je kladná, aby neplatná čísla (NAN, INF) neprošla. */
    private static function withinEnvelope(GeoPoint $point): bool
    {
        return $point->latitude >= self::MIN_LATITUDE && $point->latitude <= self::MAX_LATITUDE
            && $point->longitude >= self::MIN_LONGITUDE && $point->longitude <= self::MAX_LONGITUDE;
    }
}
