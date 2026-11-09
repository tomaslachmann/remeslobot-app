<?php

namespace App\Domain\Geocoding;

/** Návrh adresy: `label` Bára porovná s tím, co zákazník řekl, potvrzené `placeId` jde do {@see Geocoding::place()}. */
final readonly class AddressCandidate
{
    public function __construct(
        public string $placeId,
        public string $label,
    ) {}
}
