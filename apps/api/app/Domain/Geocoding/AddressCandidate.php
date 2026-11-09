<?php

namespace App\Domain\Geocoding;

/** Jedna z víc možných adres: `label` se ukáže člověku, vybrané `placeId` jde do {@see Geocoding::place()}. */
final readonly class AddressCandidate
{
    public function __construct(
        public string $placeId,
        public string $label,
    ) {}
}
