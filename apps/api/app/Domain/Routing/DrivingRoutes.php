<?php

namespace App\Domain\Routing;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\RoutingEngine;

/**
 * Doba jízdy a vzdálenost mezi dvěma polohami, nebo mezi více polohami najednou. Trasy umíme jen
 * v ČR, proto bod mimo její obálku ke službě vůbec nejde.
 *
 * Obálka je obdélník, takže do ní padne i kus Saska, Bavorska nebo Slovenska. Bod dál od silnice
 * v mapě ČR než `routing.osrm.snap_radius_meters` odmítne adaptér. Bod těsně za hranicí v pásmu,
 * které extrakt přesahuje (Žitava, Těšín), trasu dostane.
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

    /**
     * Dojezdy z každé polohy `$from` do každé polohy `$to` jedním dotazem na službu, třeba od domu
     * a od zakázek dne k místu nového termínu. Dvojice s polohou mimo obálku ke službě nejde.
     *
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     */
    public function matrix(array $from, array $to): DrivingRouteMatrix
    {
        return DrivingRouteMatrix::amongCovered(
            $from,
            $to,
            array_map(self::withinEnvelope(...), $from),
            array_map(self::withinEnvelope(...), $to),
            $this->engine->matrix(...),
        );
    }

    /** Podmínka je kladná, aby neplatná čísla (NAN, INF) neprošla. */
    private static function withinEnvelope(GeoPoint $point): bool
    {
        return $point->latitude >= self::MIN_LATITUDE && $point->latitude <= self::MAX_LATITUDE
            && $point->longitude >= self::MIN_LONGITUDE && $point->longitude <= self::MAX_LONGITUDE;
    }
}
