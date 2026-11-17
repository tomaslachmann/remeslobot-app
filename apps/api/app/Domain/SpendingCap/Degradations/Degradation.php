<?php

namespace App\Domain\SpendingCap\Degradations;

use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapState;
use App\Support\Registry\Named;

/**
 * Funkce, která nad stropem útraty firmy šetří a model nevolá (ADR 0042, návrh §1.6, K6): co z ní
 * zbude, říká její místo v kódu (věta z kódu, záznamy, finální průchod). Modul v registru
 * {@see Degradations}; jádro se podle funkce nevětví. Nová funkce = nový modul a registrace.
 */
interface Degradation extends Named
{
    /** Běží funkce při tomhle stavu stropu útraty firmy? */
    public function runsAt(SpendingCapState $state): bool;
}
