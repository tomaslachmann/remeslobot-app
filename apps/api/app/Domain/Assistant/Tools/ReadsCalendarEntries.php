<?php

namespace App\Domain\Assistant\Tools;

/**
 * Nástroj, kterým tah čte kalendář řemeslníka (výpis obsazení a nepřítomností, rozvrh dne, týdne a měsíce). Kdo
 * takový nástroj mezi nástroji tahu má ({@see TurnTools::forTurn()}), dostane ve výsledku rozvrhu i obsazení
 * a nepřítomnosti řemeslníka (#1692, #1701); režim bez něj (zákazník) je nedostane. Schopnost režimu je tak dána jeho
 * nástroji, ne jménem nástroje ani větvením podle režimu.
 */
interface ReadsCalendarEntries extends TurnTool {}
