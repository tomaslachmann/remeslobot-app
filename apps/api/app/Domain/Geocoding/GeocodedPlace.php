<?php

namespace App\Domain\Geocoding;

use App\Domain\Location\GeoPoint;

/**
 * Ověřené místo. Trvale uložit smí volající jen `placeId`; souřadnice nejvýš 30 dní, pak je znovu
 * získá přes {@see Geocoding::location()}. Text `address` patří Google: výjimka platí jen pro adresu,
 * kterou si uživatel sám vybral při psaní. Když zákazník nic nevybral, ukládá se jeho text (#818).
 * Rozbor podmínek je v #816.
 */
final readonly class GeocodedPlace
{
    public function __construct(
        public string $placeId,
        public string $address,
        public ?string $street,
        public ?string $city,
        public ?string $postalCode,
        public ?string $region,
        public ?string $country,
        public GeoPoint $point,
    ) {}
}
