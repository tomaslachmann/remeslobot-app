<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnInputs;

/**
 * Pro režim, který do vrstev 4 a 5 kontextu nic nepřidává ({@see TurnMode::context()}): firma a subjekt
 * mu stačí tak, jak je dává kontext tahu.
 */
trait NoModeContext
{
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        return ModeContext::none();
    }
}
