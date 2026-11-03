<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\AssistantTurn;

/**
 * Paměť, dokud ji nepřinese #69: parťák si zatím nic nepamatuje.
 */
final readonly class NoMemories implements MemoryRecall
{
    public function for(AssistantTurn $turn): array
    {
        return [];
    }
}
