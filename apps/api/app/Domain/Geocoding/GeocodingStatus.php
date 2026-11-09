<?php

namespace App\Domain\Geocoding;

/** Jak hledání adresy dopadlo. Každý stav vede na jinou cestu, kód mezi nimi nevybírá za člověka. */
enum GeocodingStatus: string
{
    /** Ověřené místo s polohou; vzniká až z potvrzeného návrhu. */
    case Resolved = 'resolved';
    /** Jeden nebo víc návrhů; Bára je porovná s tím, co zákazník řekl, a když se liší, zeptá se ho. */
    case NeedsConfirmation = 'needs_confirmation';
    case NotFound = 'not_found';
    /** Poskytovatel neodpověděl, nemá klíč nebo vrátil chybu; výsledek nic neříká o tom, jestli adresa existuje. */
    case Unavailable = 'unavailable';
}
