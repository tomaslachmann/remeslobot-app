<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Nástroj, jehož úspěšné volání v tahu je samo podkladem kontroly odpovědi (#1208): třeba pohled do volných
 * časů řemeslníka, po kterém Bára smí říct, že čas, který zákazník chtěl, nejde. Fakt skládá kód nástroje ze
 * vstupu svých úspěšných volání (které dny viděla, #1179), bez slov zákazníka; kontrola ho dostane mezi `facts`
 * ({@see CheckFacts}).
 */
interface CheckEvidence extends TurnTool
{
    /**
     * Podklad z volání `$calls`, která v tahu skončila bez chyby (aspoň jedno); `null`, když z nich nic doložit nejde.
     *
     * @param  non-empty-list<ToolCall>  $calls
     * @return array{kind: string, content: array<string, mixed>}|null
     */
    public function checkEvidence(array $calls): ?array;
}
