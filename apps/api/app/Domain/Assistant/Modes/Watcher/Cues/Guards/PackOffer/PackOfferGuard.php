<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\PackOffer;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Modes\Watcher\Cues\PackOffer\PackOfferCues;
use Carbon\CarbonImmutable;

/**
 * Podnět nabídky balíku pro účetní ({@see PackOfferCues}, #2442) k myšlení nepustí: řemeslníka osloví kód. Ptá se před
 * úsporným režimem a stropy, protože model nevolá; noc platí i pro něj. Ostatních podnětů se netýká.
 */
final readonly class PackOfferGuard implements CueGuard
{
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
        return PackOfferCues::exportId($cue->source_ref) === null ? null : CueVerdict::drop(CueDropReason::PackOffered);
    }
}
