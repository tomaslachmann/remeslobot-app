<?php

namespace App\Domain\Location;

/** Poloha ve stupních WGS 84. */
final readonly class GeoPoint
{
    public function __construct(
        public float $latitude,
        public float $longitude,
    ) {}
}
