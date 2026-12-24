<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Značka nástroje, jehož vstup je znění, které napsala Bára sama (otázka řemeslníkovi, vlastní zpráva zákazníkovi): volání
 * ani jeho výsledek nic nedokládají, takže je kontrola odpovědi řemeslníkovi mezi podklady nedostane
 * ({@see CheckFacts::results()}; review #1892 S2, živé přehrání #2311 kolo 4: výsledek vlastní zprávy nese i důvody její
 * kontroly a kontrola odpovědi je četla jako podklad). Nový nástroj s vlastním zněním Báry je implementace této značky,
 * jádro se podle nástroje nevětví.
 */
interface OwnWording extends TurnTool {}
