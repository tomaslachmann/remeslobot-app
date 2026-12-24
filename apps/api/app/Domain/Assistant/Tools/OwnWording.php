<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Značka nástroje, jehož volání ani výsledek nenesou pro kontrolu peněz žádný fakt z dat, jen znění, které napsala Bára
 * sama (otázka řemeslníkovi, vlastní zpráva zákazníkovi): kontrola odpovědi řemeslníkovi je mezi podklady nedostane
 * ({@see CheckFacts::results()}; review #1892 S2, živé přehrání #2311 kolo 4: výsledek vlastní zprávy nese i důvody její
 * kontroly). Znění vlastních zpráv má kontrola zvlášť jako fakt (`OwnMessages`). Nástroje termínů se zprávou značku
 * nemají: jejich výsledek nese i fakta o termínu (zbytek #2064). Jádro se podle nástroje nevětví.
 */
interface OwnWording extends TurnTool {}
