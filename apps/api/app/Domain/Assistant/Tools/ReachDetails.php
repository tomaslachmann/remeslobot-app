<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Nástroj, jehož událost u řemeslníka ({@see ToolOutcome::$reachedTradesman}, #745) nese pro kontrolu odpovědi víc
 * než své jméno: strukturovaná fakta, co přesně ta událost znamená (#1179). Skládá je kód nástroje z toho, co jeho
 * příkazy v tahu doopravdy provedly (třeba čas podrženého termínu), bez slov zákazníka a bez vstupu modelu;
 * kontrola je dostane v obsahu podkladu `reached_tradesman` vedle `event` ({@see CheckFacts}).
 */
interface ReachDetails extends TurnTool
{
    /**
     * Fakta k události jednoho volání tohoto nástroje v tahu `$turn`, z výsledku jeho příkazu `$result`. Kontrola podle nich
     * pustí text zákazníkovi, takže sem patří jen to, co se zákazník smí dozvědět: žádné interní poznámky ani důvody dohod.
     *
     * @return array<string, mixed>
     */
    public function reachDetails(AssistantTurn $turn, Result $result): array;
}
