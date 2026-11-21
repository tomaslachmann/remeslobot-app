<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;

/**
 * Nástroj, který si neúspěšná volání v tahu hlídá vlastním počítadlem pokusů ({@see AnswerAttempts}) a s posledním
 * pokusem řekne Báře, co dál. Brána u něj nehlídá opakování stejného volání ({@see ToolCalls}, #1275): přesnější strop
 * nástroje a jeho věta mají přednost před obecnou větou o opakování. Nástroj na odpověď režimu to rozhraní nepotřebuje,
 * ten se nehlídá vždy.
 */
interface OwnAttemptLimit extends TurnTool {}
