<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Značka nástroje, jehož volání ani výsledek nenesou pro kontrolu peněz žádný fakt z dat, jen znění, které napsala Bára
 * sama (otázka řemeslníkovi, vlastní zpráva zákazníkovi, zápis do Zápisníku, text dokumentu, popis práce a výhrady
 * v předávacím protokolu, zápis paměti a zápis poptávky): kontrola odpovědi řemeslníkovi je mezi podklady nedostane,
 * z tohoto tahu ({@see CheckFacts::results()}) ani z dřívějších ({@see CheckFacts::earlierResults()}; review #1892 S2,
 * review #2352 kolo 2 S2, živé přehrání #2311 kolo 4: výsledek vlastní zprávy nese i důvody její kontroly). Znění vlastních
 * zpráv z tohoto tahu má kontrola zvlášť jako fakt (`OwnMessages`). Nástroje termínů se zprávou (`offer_appointment`,
 * `reschedule_appointment`, `cancel_appointment`) značku nemají: jejich výsledek nese
 * i fakta o termínu a zpráva v nich už prošla kontrolou proti slovům řemeslníka.
 * Jádro se podle nástroje nevětví.
 */
interface OwnWording extends TurnTool {}
