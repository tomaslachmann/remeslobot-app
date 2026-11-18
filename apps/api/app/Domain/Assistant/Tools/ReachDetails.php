<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Nástroj, jehož událost u řemeslníka ({@see ToolOutcome::$reachedTradesman}, #745) nese pro kontrolu odpovědi víc
 * než své jméno: strukturovaná fakta, co přesně ta událost znamená (#1179). Jsou pevná v kódu nástroje, bez slov
 * zákazníka a bez údajů z volání; kontrola je dostane v obsahu podkladu `reached_tradesman` vedle `event`
 * ({@see CheckFacts}).
 */
interface ReachDetails extends TurnTool
{
    /**
     * Fakta k události `$event`; prázdné, když událost není tohoto nástroje.
     *
     * @return array<string, string>
     */
    public function reachDetails(string $event): array;
}
