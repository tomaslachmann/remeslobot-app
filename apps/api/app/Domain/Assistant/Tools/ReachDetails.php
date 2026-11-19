<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use Closure;

/**
 * Nástroj, jehož událost u řemeslníka ({@see ToolOutcome::$reachedTradesman}, #745) nese pro kontrolu odpovědi víc
 * než své jméno: strukturovaná fakta, co přesně ta událost znamená (#1179). Skládá je kód nástroje z toho, co jeho
 * příkazy v tahu doopravdy provedly (třeba čas podrženého termínu), bez slov zákazníka a bez vstupu modelu;
 * kontrola je dostane v obsahu podkladu `reached_tradesman` vedle `event` ({@see CheckFacts}).
 */
interface ReachDetails extends TurnTool
{
    /**
     * Fakta k události `$event` tahu `$turn`; prázdné, když událost není tohoto nástroje. `$results` vrátí
     * výsledky příkazů, které v tahu provedla jeho volání bez chyby, od nejstaršího; dohledají se, až když je
     * nástroj zavolá, takže nástroj, kterému událost nepatří, je nedohledává.
     *
     * @param  Closure(): list<Result>  $results
     * @return array<string, mixed>
     */
    public function reachDetails(string $event, AssistantTurn $turn, Closure $results): array;
}
