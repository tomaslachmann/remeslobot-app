<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\ClaimChecks\CheckFacts;

/**
 * Nástroj, jehož úspěšné volání v tahu je samo podkladem kontroly odpovědi (#1208): třeba pohled do volných
 * časů řemeslníka, po kterém Bára smí říct, že čas, který zákazník chtěl, nejde. Fakt je pevný v kódu nástroje,
 * bez slov zákazníka a bez údajů z volání; kontrola ho dostane mezi `facts` ({@see CheckFacts}).
 */
interface CheckEvidence extends TurnTool
{
    /**
     * Podklad, který tah dostane, když nástroj v tahu aspoň jednou proběhl bez chyby.
     *
     * @return array{kind: string, content: array<string, string>}
     */
    public function checkEvidence(): array;
}
