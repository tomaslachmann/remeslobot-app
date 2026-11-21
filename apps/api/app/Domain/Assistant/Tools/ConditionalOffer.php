<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantTurn;

/**
 * Nástroj, který se tahu nabízí jen za podmínky ze stavu firmy (#196): {@see TurnTools::forTurn()} ho mezi nástroje
 * tahu dá, jen když {@see offered()} vrátí `true`. Nástroje tahu se skládají jednou, na začátku tahu (vrstva 1
 * kontextu). Tah, kterému se stav změní uprostřed, má nástroje dál stejné, protože historie s voláním nástroje bez
 * jeho definice neplatí ({@see \App\Domain\Ai\Prompt::answering()}). Podmínku proto nástroj hlídá i při provedení.
 */
interface ConditionalOffer extends TurnTool
{
    /** Nabídnout nástroj tahu `$turn`? Čte ve firmě tahu z `CompanyContext::run()` volajícího. */
    public function offered(AssistantTurn $turn): bool;
}
