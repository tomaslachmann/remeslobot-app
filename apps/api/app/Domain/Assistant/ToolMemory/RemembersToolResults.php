<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use Carbon\CarbonImmutable;

/**
 * Režim s pamětí nástrojů (CONTEXT: Paměť nástrojů, #1660): jen takový režim výsledky nástrojů ukládá a další tah
 * nad týmž subjektem je dostane ve vrstvě 5 ({@see ToolMemory}). Režim bez rozhraní nezapisuje ani nečte.
 * Jádro se podle režimu nevětví; o délce paměti rozhoduje zásada režimu.
 */
interface RemembersToolResults extends TurnMode
{
    public function toolMemory(): ToolMemoryPolicy;

    /**
     * Od kdy subjekt tahu patří týmž lidem (#1662): výsledky z tahů založených dřív se nepřehrají, ani když jsou
     * v okně zásady. Režim, jehož subjekt lidi nemění, vrací `null`. Čte ve firmě tahu z `CompanyContext::run()` volajícího.
     */
    public function toolMemorySince(AssistantTurn $turn): ?CarbonImmutable;

    /**
     * Ze kterých subjektů a pod kterými zákazníky se paměť tahu přehraje (#1719): spojí se tu, co je teď jeden
     * rozhovor (sloučení lidí, přiřazení místnosti). Čte ve firmě tahu z `CompanyContext::run()` volajícího.
     */
    public function toolMemoryReach(AssistantTurn $turn): ToolMemoryReach;
}
