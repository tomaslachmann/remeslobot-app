<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\Modes\TurnMode;

/**
 * Režim s pamětí nástrojů (CONTEXT: Paměť nástrojů, #1660): jen takový režim výsledky nástrojů ukládá a další tah
 * nad týmž subjektem je dostane ve vrstvě 5 ({@see ToolMemory}). Režim bez rozhraní nezapisuje ani nečte.
 * Jádro se podle režimu nevětví; o délce paměti rozhoduje zásada režimu.
 */
interface RemembersToolResults extends TurnMode
{
    public function toolMemory(): ToolMemoryPolicy;
}
