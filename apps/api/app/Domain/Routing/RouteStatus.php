<?php

namespace App\Domain\Routing;

/**
 * Jak výpočet trasy dopadl. Kromě `found` žádný stav nedává čas ani vzdálenost: kód je nehádá
 * a Bára se místo toho zeptá.
 */
enum RouteStatus: string
{
    case Found = 'found';
    /** Bod leží mimo ČR, nebo v dosahu mapy není žádná silnice, ke které by šel přiřadit. */
    case OutsideCoverage = 'outside_coverage';
    /** Oba body jsou na mapě, ale silnice je nespojuje. */
    case NoRoute = 'no_route';
    /** Služba neodpověděla včas nebo vrátila chybu; výsledek nic neříká o tom, jestli trasa existuje. */
    case Unavailable = 'unavailable';
}
