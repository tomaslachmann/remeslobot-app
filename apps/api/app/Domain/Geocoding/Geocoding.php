<?php

namespace App\Domain\Geocoding;

/**
 * Port geocodingu: z adresy, jak ji člověk řekl nebo napsal, udělá návrhy míst a z potvrzeného
 * návrhu ověřené místo s polohou. Skutečný je Google Places, v testech fake.
 *
 * Kód adresu nerozkládá ani nehádá (ADR 0041) a mezi návrhy nevybírá. Výpadek ani chybějící klíč
 * nevyhazuje, vrátí stav `unavailable`, aby domluva mohla pokračovat bez ověřené adresy. Volá
 * síť, proto nepatří dovnitř transakce.
 */
interface Geocoding
{
    /**
     * Návrhy adresy. Adresa jde k poskytovateli beze změny. Kód mezi návrhy nevybírá, protože ani
     * jediný návrh není sám jistá adresa: „Dlouhá 1“ může vrátit jen „Dlouhá 12“ v jiné obci. Bára
     * návrh porovná s tím, co zákazník řekl, a když se liší, zeptá se ho.
     */
    public function search(string $address): GeocodingResult;

    /** Místo z potvrzeného návrhu nebo uložený odkaz na něj. Jen tady vzniká `resolved`. */
    public function place(string $placeId): GeocodingResult;

    /** Jen poloha uloženého místa, pro výpočet dojezdů. Smí pocházet z krátkodobé paměti firmy. */
    public function location(string $placeId): PlaceLocation;
}
