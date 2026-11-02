<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\AssistantTurn;

/**
 * Paměť k subjektu tahu podle režimu (CONTEXT: Paměť; návrh §4.2), do vrstvy 5 kontextu.
 * V režimech zákazníka jen fakta o tomto člověku a jeho zakázkách, nic o řemeslníkovi ani
 * pravidla. Skutečné vybavování přinese paměť (#69); do té doby je vázaná {@see NoMemories}.
 */
interface MemoryRecall
{
    /**
     * Fakta jako věty, od nejnovějšího. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return list<string>
     */
    public function for(AssistantTurn $turn): array;
}
