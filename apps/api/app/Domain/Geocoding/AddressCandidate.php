<?php

namespace App\Domain\Geocoding;

/** Návrh adresy k potvrzení: `label` se ukáže člověku, potvrzené `placeId` jde do {@see Geocoding::place()}. */
final readonly class AddressCandidate
{
    public function __construct(
        public string $placeId,
        public string $label,
    ) {}
}
