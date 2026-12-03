<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Nástroj, jehož úspěšné volání v tahu je samo podkladem kontroly odpovědi (#1208): třeba pohled do volných
 * časů řemeslníka, po kterém Bára smí říct, že čas, který zákazník chtěl, nejde. Fakt skládá kód nástroje ze
 * vstupu svých úspěšných volání (které dny viděla, #1179) a z výsledku, který k nim sám vrátil (od kdy okna
 * jsou), bez slov zákazníka; kontrola ho dostane mezi `facts` ({@see CheckFacts}).
 */
interface CheckEvidence extends TurnTool
{
    /**
     * Podklady z volání `$calls`, která v tahu skončila bez chyby (aspoň jedno), každé s výsledkem, jak ho model
     * dostal; prázdný seznam, když z nich nic doložit nejde.
     *
     * @param  non-empty-list<array{ToolCall, ToolResult}>  $calls
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function checkEvidence(array $calls): array;
}
