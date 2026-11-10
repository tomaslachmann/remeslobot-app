<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Memories\Recall\Recollection;

/**
 * Co si Bára v tahu vybaví ze své paměti (CONTEXT: Paměť; návrh vybavování v #285). Před kým
 * mluví, a tedy co si smí vybavit, říká režim tahu; odkud paměť je, ví implementace. Další zdroj
 * (dokumenty, katalog) je druhá implementace za tímto rozhraním.
 *
 * TODO(#902): co se vybaví, když se tah dotkne člověka nebo zakázky (`about`).
 */
interface MemoryRecall
{
    /**
     * Co má Bára v hlavě pořád, od začátku tahu: od nejnovějšího a kolik dalších se nevešlo.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function standing(AssistantTurn $turn): Recollection;
}
