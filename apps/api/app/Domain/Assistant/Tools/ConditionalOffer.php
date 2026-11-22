<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantTurn;

/**
 * Nástroj, který se tahu nabízí jen za podmínky ze stavu firmy (#196): {@see TurnTools::forTurn()} ho mezi nástroje
 * tahu dá, jen když {@see offered()} vrátí `true`. Nástroje tahu se skládají jednou, na začátku tahu (vrstva 1
 * kontextu). Tah, kterému se stav změní uprostřed, má nástroje dál stejné, protože historie s voláním nástroje bez
 * jeho definice neplatí ({@see Prompt::answering()}).
 *
 * Pravidlo rozhraní: nástroj musí tutéž podmínku hlídat i při provedení ({@see TurnTool::run()}). Brána pouští
 * nástroj podle režimu (`ModeAllowlistStep`), ne podle nabídky tahu, a tah, který podmínku přejde uprostřed, nástroj
 * dál má. Nabídka a provedení proto volají jednu kontrolu, ne dvě.
 */
interface ConditionalOffer extends TurnTool
{
    /** Nabídnout nástroj tahu `$turn`? Čte ve firmě tahu z `CompanyContext::run()` volajícího. */
    public function offered(AssistantTurn $turn): bool;
}
