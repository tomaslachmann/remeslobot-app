<?php

namespace App\Domain\Geocoding;

/** Výsledek hledání adresy: místo jen u `resolved`, možnosti jen u `ambiguous`. */
final readonly class GeocodingResult
{
    /**
     * @param  list<AddressCandidate>  $candidates
     */
    private function __construct(
        public GeocodingStatus $status,
        public ?GeocodedPlace $place,
        public array $candidates,
    ) {}

    public static function resolved(GeocodedPlace $place): self
    {
        return new self(GeocodingStatus::Resolved, $place, []);
    }

    /**
     * @param  list<AddressCandidate>  $candidates
     */
    public static function ambiguous(array $candidates): self
    {
        return new self(GeocodingStatus::Ambiguous, null, $candidates);
    }

    public static function notFound(): self
    {
        return new self(GeocodingStatus::NotFound, null, []);
    }

    public static function unavailable(): self
    {
        return new self(GeocodingStatus::Unavailable, null, []);
    }
}
