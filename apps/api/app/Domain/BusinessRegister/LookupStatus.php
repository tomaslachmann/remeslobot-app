<?php

namespace App\Domain\BusinessRegister;

/**
 * Jak hledání v registru dopadlo. Kromě `found` vede každý stav na jinou cestu seznámení
 * (IČO, nová živnost, údaje řečené ručně), takže hledání nikdy neuvízne.
 */
enum LookupStatus: string
{
    case Found = 'found';
    case NotFound = 'not_found';
    /** Dotazu odpovídá víc subjektů, než registr vrátí; je potřeba upřesnit nebo říct IČO. */
    case TooMany = 'too_many';
    /** Registr neodpověděl včas nebo vrátil chybu; výsledek nic neříká o tom, jestli subjekt existuje. */
    case Unavailable = 'unavailable';
}
