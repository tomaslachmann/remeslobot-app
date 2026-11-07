<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Subjects\TurnInputs;

/**
 * Konec tahu, který předá modul režimu dál: vstupy, na které tah odpovídal, a poslední odpověď
 * modelu: bez volání nástrojů, nebo s voláním, které tah ukončilo. Záloha jde jinudy (`TurnMode::fallBack`).
 */
final readonly class TurnEnd
{
    public function __construct(
        public AssistantTurn $turn,
        public TurnInputs $inputs,
        public Reply $reply,
    ) {}
}
