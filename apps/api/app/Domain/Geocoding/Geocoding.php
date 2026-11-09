<?php

namespace App\Domain\Geocoding;

use App\Support\Registry\Named;

/**
 * Port geocodingu: z adresy, jak ji člověk řekl nebo napsal, udělá ověřené místo s polohou.
 * Skutečný je Google Places, v testech fake. Port je zároveň ovladač v registru, proto má jméno;
 * vybírá se v `geocoding.driver`.
 *
 * Kód adresu nerozkládá ani nehádá (ADR 0041): když je možností víc nebo žádná, řekne to výsledek
 * a Bára se doptá člověka. Výpadek ani chybějící klíč nevyhazuje, vrátí stav `unavailable`, aby
 * domluva mohla pokračovat bez ověřené adresy. Volá síť, proto nepatří dovnitř transakce.
 */
interface Geocoding extends Named
{
    /** Adresa jde k poskytovateli beze změny. Jedna shoda je rovnou i s polohou. */
    public function search(string $address): GeocodingResult;

    /** Možnost, kterou si člověk vybral z víc shod, nebo uložený odkaz na místo. Vždy čerstvá data. */
    public function place(string $placeId): GeocodingResult;

    /** Jen poloha uloženého místa, pro výpočet dojezdů. Smí pocházet z krátkodobé paměti firmy. */
    public function location(string $placeId): PlaceLocation;
}
