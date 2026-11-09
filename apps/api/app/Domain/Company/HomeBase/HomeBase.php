<?php

namespace App\Domain\Company\HomeBase;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Location\GeoPoint;

/**
 * Výchozí místo člena firmy (CONTEXT: Výchozí místo): bydliště nebo dílna, odkud vyjíždí. Adresa
 * je text, jak ho člen řekl; kód jí nerozumí (ADR 0041). Polohu nese jedním ze dvou způsobů:
 *
 * - `placeId`: trvalý odkaz na ověřené místo z geocodingu. Souřadnice z Google se smí držet
 *   nejvýš 30 dní (#816), proto se neukládají a polohu vrací {@see MemberHomeBases::location()}.
 * - `point`: vlastní souřadnice, které z Google nejsou (ukázková data).
 *
 * Bez obojího je to jen adresa bez polohy (geocoding neodpověděl nebo místo nezná).
 * Vzniká u volajícího jako vstup akce, proto se ověřuje až v akci ({@see self::validated()}).
 *
 * TODO(#296): adresa bydliště je osobní údaj člena (ADR 0040).
 */
final readonly class HomeBase
{
    /** Délku hlídá i CHECK `memberships_home_base_check`. */
    public const int MAX_ADDRESS_LENGTH = 500;

    public function __construct(
        public string $address,
        public ?string $placeId = null,
        public ?GeoPoint $point = null,
    ) {}

    /**
     * Adresa na jeden řádek a ověřený tvar polohy.
     *
     * @throws Rejection `invalid_home_base`
     */
    public function validated(): self
    {
        $address = TradesmanProfile::clean($this->address);
        if ($address === null || mb_strlen($address) > self::MAX_ADDRESS_LENGTH) {
            throw new Rejection('invalid_home_base', 'Výchozí místo musí mít adresu nejvýš '.self::MAX_ADDRESS_LENGTH.' znaků dlouhou.');
        }
        if ($this->placeId === '' || ($this->placeId !== null && $this->point !== null)) {
            throw new Rejection('invalid_home_base', 'Výchozí místo má buď odkaz na ověřené místo, nebo vlastní souřadnice.');
        }
        // Podmínka je kladná, aby neplatná čísla (NAN, INF) neprošla.
        if ($this->point !== null && ! (abs($this->point->latitude) <= 90.0 && abs($this->point->longitude) <= 180.0)) {
            throw new Rejection('invalid_home_base', 'Souřadnice výchozího místa nejsou platná poloha.');
        }

        return new self($address, $this->placeId, $this->point);
    }

    public function equals(self $other): bool
    {
        return $this->address === $other->address
            && $this->placeId === $other->placeId
            && $this->point?->latitude === $other->point?->latitude
            && $this->point?->longitude === $other->point?->longitude;
    }
}
