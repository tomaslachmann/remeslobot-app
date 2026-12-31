<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\OverdueInvoices;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\InvoiceOverdueCues;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\OverdueInvoices;
use App\Domain\Rules\Activities\Activities;
use Carbon\CarbonImmutable;

/**
 * Podnět faktury po splatnosti pustí k myšlení, jen když má firma jejich hlídání zapnuté ({@see OverdueInvoices}, #2540).
 * Ptá se při probuzení, ne při vystavení: vypnutí tak platí i pro faktury už vystavené a po zapnutí nechybí ty, které
 * vznikly mezitím. Co přešlo do splatnosti při vypnutém hlídání, se zpětně nehlásí. Ostatních podnětů se netýká.
 */
final readonly class OverdueInvoicesGuard implements CueGuard
{
    public function __construct(private Activities $activities) {}

    public function name(): string
    {
        return 'overdue_invoices';
    }

    public function kinds(): array
    {
        return [CueKind::Timer];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return InvoiceOverdueCues::isSource($cue->source_ref) && ! $this->activities->enabled(OverdueInvoices::NAME) ? CueVerdict::drop(CueDropReason::ActivityOff) : null;
    }
}
