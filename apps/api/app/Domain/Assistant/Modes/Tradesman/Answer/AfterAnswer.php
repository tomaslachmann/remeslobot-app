<?php

namespace App\Domain\Assistant\Modes\Tradesman\Answer;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;

/**
 * Co se má stát, až tah řemeslníkovi odpoví ({@see TradesmanFinish::finish()}): krok, o kterém jde rozhodnout teprve
 * nad celým deníkem tahu, ne uprostřed něj. Moduly pod {@see AssistantServiceProvider::AFTER_TRADESMAN_ANSWER};
 * konec tahu je nezná jménem. Po pádu se volá znovu se stejným tahem, proto zapisuje pod klíčem tahu.
 */
interface AfterAnswer
{
    public function afterAnswer(AssistantTurn $turn): void;
}
