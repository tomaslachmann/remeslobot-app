<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Routing\DrivingRoute;

/** Doba a vzdálenost z odpovědi OSRM jako dojezd; stejně pro trasu i pro buňku matice. */
final class OsrmMeasure
{
    /**
     * Sekundy a metry zaokrouhlené na celé jednotky; `null`, když některé není nezáporné číslo.
     */
    public static function route(mixed $duration, mixed $distance): ?DrivingRoute
    {
        return self::isLength($duration) && self::isLength($distance)
            ? DrivingRoute::found((int) round($duration), (int) round($distance))
            : null;
    }

    /** @phpstan-assert-if-true int|float $value */
    private static function isLength(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0;
    }
}
