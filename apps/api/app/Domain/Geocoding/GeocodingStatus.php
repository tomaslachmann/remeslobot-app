<?php

namespace App\Domain\Geocoding;

/** Jak hledání adresy dopadlo. Každý stav vede na jinou cestu, kód mezi nimi nevybírá za člověka. */
enum GeocodingStatus: string
{
    /** Jedna jistá adresa s polohou. */
    case Resolved = 'resolved';
    /** Možností je víc; vybrat musí člověk. */
    case Ambiguous = 'ambiguous';
    case NotFound = 'not_found';
    /** Poskytovatel neodpověděl, nemá klíč nebo vrátil chybu; výsledek nic neříká o tom, jestli adresa existuje. */
    case Unavailable = 'unavailable';
}
