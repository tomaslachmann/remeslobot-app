<?php

namespace App\Domain\Routing;

use App\Support\Registry\Named;

/**
 * Port výpočtu trasy autem. Skutečný je vlastní OSRM, v testech fake; oba jsou moduly ve složce
 * `Drivers` a vybírají se jménem v `routing.driver`. Kód aplikace volá {@see DrivingRoutes},
 * která napřed ověří, že body leží v ČR.
 *
 * Výpadek ani bod bez silnice nevyhazuje: vrátí stav v {@see DrivingRoute}.
 */
interface RoutingEngine extends Named
{
    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute;
}
