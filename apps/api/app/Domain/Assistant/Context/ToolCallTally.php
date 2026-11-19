<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\NotesTool;

/**
 * Stav volání nástrojů tahu po odpovědi modelu, ze kterého výsledky nástrojů skládají větu o stropu
 * ({@see TurnContext::toolResults()}). Čísla i pořadí dávají kroky tahu, ne text.
 */
final readonly class ToolCallTally
{
    /**
     * @param  int  $calls  volání do rady i stropu ({@see TurnMode::toolCallAdvice()}, {@see TurnMode::toolCallLimit()}),
     *                      bez provedených poznámek
     * @param  int  $notes  provedené poznámky ({@see NotesTool}); mají vlastní pojistku se stropem režimu
     * @param  string|null  $notesBehind  nástroj poznámek ({@see NotesTool}), po jehož posledním zápisu přišel další
     *                                    provedený krok; `null` = poznámky sedí, nebo v tahu žádné nejsou
     */
    public function __construct(
        public int $calls,
        public int $notes,
        public ?string $notesBehind = null,
    ) {}
}
