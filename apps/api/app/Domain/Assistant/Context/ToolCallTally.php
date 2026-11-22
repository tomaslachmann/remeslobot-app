<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\NotesTool;

/**
 * Stav volání nástrojů tahu po odpovědi modelu, ze kterého výsledky nástrojů skládají radu a připomínku zápisu
 * ({@see TurnContext::toolResults()}). Čísla i pořadí dávají kroky tahu, ne text.
 */
final readonly class ToolCallTally
{
    /**
     * @param  int  $calls  volání do rady ({@see TurnMode::toolCallAdvice()}), bez provedených poznámek ({@see NotesTool})
     * @param  string|null  $notesBehind  nástroj poznámek ({@see NotesTool}), který zaostal: po jeho posledním zápisu přišel
     *                                    další provedený krok, nebo zápis v tahu chybí a nástroj u poptávky uspěl
     *                                    (rozhoduje `ToolCalls::tally()`); `null` = poznámky sedí
     */
    public function __construct(
        public int $calls,
        public ?string $notesBehind = null,
    ) {}
}
