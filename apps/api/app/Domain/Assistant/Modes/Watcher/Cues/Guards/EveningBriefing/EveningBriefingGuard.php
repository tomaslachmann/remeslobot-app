<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\EveningBriefing;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\SpendingCap\Degradations\Degradations;
use App\Domain\SpendingCap\Degradations\EveningBriefing\EveningBriefingDegradation;
use Carbon\CarbonImmutable;

/**
 * Nad měkkým stropem útraty běží porada jen ráno (#196, #1137): večerní porada se sloučí do nejbližší
 * ranní. Podněty, které na večerní čekají, na ni dál odkazují (`merged_into`) a ranní porada je
 * přečte přes řetěz ({@see CueVerdict::mergeInto()}). Kdy večerní porada jede, říká degradace
 * {@see EveningBriefingDegradation} v registru {@see Degradations}; stráž stav stropu sama nečte.
 * Ranní poradu nechá být.
 */
final readonly class EveningBriefingGuard implements CueGuard
{
    public function __construct(private Degradations $degradations, private Briefings $briefings) {}

    public function name(): string
    {
        return 'evening_briefing';
    }

    public function kinds(): array
    {
        return [CueKind::Clock];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        if (! $this->briefings->isEvening($cue) || $this->degradations->runs(EveningBriefingDegradation::NAME, $cue->company_id)) {
            return null;
        }

        return CueVerdict::mergeInto($this->briefings->morning($now));
    }
}
