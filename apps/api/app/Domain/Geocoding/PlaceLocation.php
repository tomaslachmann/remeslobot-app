<?php

namespace App\Domain\Geocoding;

use App\Domain\Location\GeoPoint;

/** Poloha uloženého místa: bod jen u `resolved`, jinak stav jako u {@see GeocodingResult}. */
final readonly class PlaceLocation
{
    private function __construct(
        public GeocodingStatus $status,
        public ?GeoPoint $point,
    ) {}

    public static function of(GeoPoint $point): self
    {
        return new self(GeocodingStatus::Resolved, $point);
    }

    public static function from(GeocodingResult $result): self
    {
        return $result->place === null
            ? new self($result->status, null)
            : self::of($result->place->point);
    }
}
