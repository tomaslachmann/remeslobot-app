<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Domain\Rooms\Outbound\Stops\StopFacts;

/**
 * Přeověření, které umí Báře říct, proč zprávu stáhlo (#1522): větu dostane jako fakt všude, kde čte staženou zprávu
 * ({@see StopFacts}). Přeověření bez této schopnosti zůstává jen kódem.
 */
interface ExplainsStop extends Recheck
{
    /** Proč zpráva neodešla, jednou větou v minulém čase: důvod mezitím mohl pominout. */
    public function whyNotSent(): string;
}
