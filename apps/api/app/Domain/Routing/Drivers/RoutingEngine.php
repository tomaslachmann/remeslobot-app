<?php

namespace App\Domain\Routing\Drivers;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRouteMatrix;
use App\Domain\Routing\DrivingRoutes;
use App\Support\Registry\Named;

/**
 * Ovladač výpočtu trasy autem. Skutečný je vlastní OSRM, v testech fake; každý je modul
 * v podsložce `Drivers` a vybírá se jménem v `routing.driver`. Aplikace ovladač nevolá přímo,
 * jde přes {@see DrivingRoutes}, která napřed ověří, že body leží v ČR.
 *
 * Výpadek ani bod bez silnice nevyhazuje: vrátí stav v {@see DrivingRoute}.
 */
interface RoutingEngine extends Named
{
    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute;

    /**
     * Dojezdy z každé polohy `$from` do každé polohy `$to` jedním dotazem. Oba seznamy jsou neprázdné.
     *
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     */
    public function matrix(array $from, array $to): DrivingRouteMatrix;
}
