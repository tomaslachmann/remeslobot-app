<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Rules\Activities\Activities;

/**
 * Podněty faktur po splatnosti ve firmě, která má jejich hlídání vypnuté nebo o něm dohodu nemá ({@see OverdueInvoices}, #2540).
 * Ptá se stráž při probuzení i porada, když bere podněty do ní slité: dohoda platí od chvíle, kdy vznikne.
 */
final readonly class UnwatchedInvoices
{
    public function __construct(private Activities $activities) {}

    public function contains(AssistantCue $cue): bool
    {
        return InvoiceOverdueCues::isSource($cue->source_ref) && ! $this->activities->enabled(OverdueInvoices::NAME);
    }
}
