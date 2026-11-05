<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Discards\DiscardedEntry;

/**
 * Stav slotů po okně, položky okna, které stabilizátor zahodil (zapisují se do tahu), a nejasné
 * opravy okna: jen s klíči řádků bloku a se změnami, které kvůli nim do bloku nešly.
 */
final readonly class WindowResult
{
    /**
     * @param  list<DiscardedEntry>  $discarded
     * @param  list<AmbiguousCorrection>  $ambiguous  opravy, které jmenují aspoň jeden slot bloku
     * @param  list<SlotChange>  $proposed  zadržené změny slotů, které opravy jmenují
     */
    public function __construct(public Block $block, public array $discarded, public array $ambiguous = [], public array $proposed = []) {}
}
