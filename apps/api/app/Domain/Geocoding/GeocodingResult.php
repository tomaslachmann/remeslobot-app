<?php

namespace App\Domain\Geocoding;

/** Výsledek hledání adresy: místo jen u `resolved`, návrhy jen u `needs_confirmation`. */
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
    public static function needsConfirmation(array $candidates): self
    {
        return new self(GeocodingStatus::NeedsConfirmation, null, $candidates);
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
