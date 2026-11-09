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

    /** Google nejvyšší délku `place_id` neuvádí; strop jen brání ukládat libovolně dlouhý text. Hlídá ho i CHECK. */
    public const int MAX_PLACE_ID_LENGTH = 512;

    public function __construct(
        public string $address,
        public ?string $placeId = null,
        public ?GeoPoint $point = null,
    ) {}

    /**
     * Adresa i odkaz na místo na jeden řádek bez neviditelných znaků a ověřený tvar polohy.
     *
     * @throws Rejection `invalid_home_base`
     */
    public function validated(): self
    {
        $address = TradesmanProfile::clean($this->address);
        if ($address === null || mb_strlen($address) > self::MAX_ADDRESS_LENGTH) {
            throw new Rejection('invalid_home_base', 'Výchozí místo musí mít adresu nejvýš '.self::MAX_ADDRESS_LENGTH.' znaků dlouhou.');
        }
        $placeId = TradesmanProfile::clean($this->placeId);
        if ($this->placeId !== null && ($placeId === null || mb_strlen($placeId) > self::MAX_PLACE_ID_LENGTH || $this->point !== null)) {
            throw new Rejection('invalid_home_base', 'Výchozí místo má buď odkaz na ověřené místo nejvýš '.self::MAX_PLACE_ID_LENGTH.' znaků dlouhý, nebo vlastní souřadnice.');
        }
        // NAN a INF sem nedojdou: `Jsonb::encode` na nich spadne už při zápisu vstupu příkazu. Hlídá se jen rozsah.
        if ($this->point !== null && (abs($this->point->latitude) > 90.0 || abs($this->point->longitude) > 180.0)) {
            throw new Rejection('invalid_home_base', 'Souřadnice výchozího místa nejsou platná poloha.');
        }

        return new self($address, $placeId, $this->point);
    }

    public function equals(self $other): bool
    {
        return $this->address === $other->address
            && $this->placeId === $other->placeId
            && $this->point?->latitude === $other->point?->latitude
            && $this->point?->longitude === $other->point?->longitude;
    }
}
