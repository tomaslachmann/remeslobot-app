<?php

namespace App\Domain\Routing;

use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\Drivers\Osrm\OsrmRouting;
use App\Support\Registry\Named;

/**
 * Port výpočtu trasy autem. Skutečný je vlastní OSRM ({@see OsrmRouting}), v testech fake
 * ({@see FakeRouting}). Vybírá se jménem v `routing.driver`. Kód aplikace volá
 * {@see DrivingRoutes}, která napřed ověří, že body leží v ČR.
 *
 * Výpadek ani bod bez silnice nevyhazuje: vrátí stav v {@see DrivingRoute}.
 */
interface RoutingEngine extends Named
{
    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute;
}
