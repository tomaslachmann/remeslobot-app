<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\PackOffer;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Modes\Watcher\Cues\PackOffer\PackOfferCues;
use App\Domain\Exports\DuePackOffer;
use Carbon\CarbonImmutable;

/**
 * Podnět nabídky balíku pro účetní ({@see PackOfferCues}, #2442) pustí k myšlení, dokud je co nabízet: nabídku posoudí Bára
 * podle dohod. Ostatních podnětů se netýká.
 */
final readonly class PackOfferGuard implements CueGuard
{
    public function __construct(private DuePackOffer $offer) {}

    public function name(): string
    {
        return 'pack_offer';
    }

    public function kinds(): array
    {
        return [CueKind::Timer];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $exportId = PackOfferCues::exportId($cue->source_ref);

        return $exportId === null || $this->offer->open($exportId) ? null : CueVerdict::drop(CueDropReason::PackSettled);
    }
}
