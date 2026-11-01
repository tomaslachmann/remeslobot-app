<?php

namespace App\Domain\Actions;

/**
 * Pevná hranice: omezení, které žádné pravidlo ani samostatnost nepřebije
 * (CONTEXT: Pevná hranice). Vrací důvod odmítnutí, nebo null.
 */
interface HardLimit
{
    public function check(Actor $actor, Action $action): ?string;
}
