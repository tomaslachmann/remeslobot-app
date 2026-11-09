<?php

namespace App\Domain\Geocoding;

/** Poloha uloženého místa: souřadnice jen u `resolved`, jinak stav jako u {@see GeocodingResult}. */
final readonly class PlaceLocation
{
    private function __construct(
        public GeocodingStatus $status,
        public ?float $latitude,
        public ?float $longitude,
    ) {}

    public static function of(float $latitude, float $longitude): self
    {
        return new self(GeocodingStatus::Resolved, $latitude, $longitude);
    }

    public static function from(GeocodingResult $result): self
    {
        return $result->place === null
            ? new self($result->status, null, null)
            : self::of($result->place->latitude, $result->place->longitude);
    }
}
