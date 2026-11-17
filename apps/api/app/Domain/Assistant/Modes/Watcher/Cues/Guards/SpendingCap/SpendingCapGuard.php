<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use Carbon\CarbonImmutable;

/**
 * Nad tvrdým stropem útraty jen ranní porada (#196): každý podnět kromě ranní porady se do ní sloučí.
 * Měkký strop hlídají `SoftCapBatchGuard` (dávka podnětů `event`) a `EveningBriefingGuard`.
 */
final readonly class SpendingCapGuard implements CueGuard
{
    public function __construct(private SpendingCap $cap, private Briefings $briefings) {}

    public function name(): string
    {
        return 'spending_cap';
    }

    public function kinds(): array
    {
        return CueKind::cases();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return match ($this->cap->state($cue->company_id)) {
            SpendingCapState::Below, SpendingCapState::Soft => null,
            SpendingCapState::Hard => $this->briefings->isMorning($cue)
                ? null
                : CueVerdict::mergeInto($this->briefings->morning($now)),
        };
    }
}
