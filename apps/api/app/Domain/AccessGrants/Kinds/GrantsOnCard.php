<?php

namespace App\Domain\AccessGrants\Kinds;

/**
 * Značka druhu přístupu ({@see AccessKind}), který telefon umí povolit z karty nabídky: žádost o oprávnění systému zná
 * aplikace (oznámení, kalendář, kontakty). Druh bez značky kartu s „Povolit“ nedostane, ať karta neslibuje, co telefon neumí (#1635):
 * přesměrování hovorů potřebuje telefonii (#45).
 */
interface GrantsOnCard {}
