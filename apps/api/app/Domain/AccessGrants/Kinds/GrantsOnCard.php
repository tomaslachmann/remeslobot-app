<?php

namespace App\Domain\AccessGrants\Kinds;

/**
 * Značka druhu přístupu ({@see AccessKind}), který telefon umí povolit z karty nabídky: žádost o oprávnění systému zná
 * aplikace (kalendář, kontakty). Druh bez značky kartu s „Povolit“ nedostane, ať karta neslibuje, co telefon neumí (#1635):
 * oznámení potřebují balíček oznámení a přesměrování hovorů telefonii (#45).
 */
interface GrantsOnCard {}
