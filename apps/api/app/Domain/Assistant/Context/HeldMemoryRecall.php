<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Memories\Recall\Recollection;
use App\Domain\Memories\Recall\Recollections;

/**
 * Vybavování z paměti, kterou Bára drží (#915): posluchače řekne režim tahu, co před ním smí
 * zaznít, hlídá paměť sama ({@see Recollections}). Platnost se čte k začátku tahu, stejně jako
 * scénář a tón, aby se kontext tahu při obnovení nezměnil.
 */
final readonly class HeldMemoryRecall implements MemoryRecall
{
    public function __construct(
        private TurnModes $modes,
        private Recollections $recollections,
    ) {}

    public function standing(AssistantTurn $turn): Recollection
    {
        return $this->recollections->standing($this->modes->of($turn->mode)->memoryAudience($turn), $turn->startedAt);
    }
}
