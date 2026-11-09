<?php

namespace App\Domain\Location;

/**
 * Poloha ve stupních WGS 84.
 *
 * TODO(#818): `GeocodedPlace` z #816 má převzít tento typ, až adresa ponese ověřenou polohu.
 */
final readonly class GeoPoint
{
    public function __construct(
        public float $latitude,
        public float $longitude,
    ) {}
}
