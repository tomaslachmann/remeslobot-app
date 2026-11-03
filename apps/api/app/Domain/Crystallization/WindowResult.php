<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Discards\DiscardedEntry;

/** Stav slotů po okně a položky okna, které stabilizátor zahodil (zapisují se do tahu). */
final readonly class WindowResult
{
    /** @param  list<DiscardedEntry>  $discarded */
    public function __construct(public Block $block, public array $discarded) {}
}
