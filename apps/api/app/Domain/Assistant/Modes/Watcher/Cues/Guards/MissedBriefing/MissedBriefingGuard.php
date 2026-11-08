<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\MissedBriefing;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use Carbon\CarbonImmutable;

/**
 * Ranní poradu večer nikdo nedělá: když na ni po výpadku přijde řada pozdě a nikdo do ní nic
 * neodložil, propadne (rozhodnutí manažera 8. 11. 2026, #534). Porada se sloučenými podněty platí
 * dál, jinak by se ztratilo, co na ni čeká.
 */
final readonly class MissedBriefingGuard implements CueGuard
{
    public function name(): string
    {
        return 'missed_briefing';
    }

    public function kinds(): array
    {
        return [CueKind::Clock];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return Briefings::isPastCatchUp($cue->due_at, $now) && ! AssistantCue::query()->where('merged_into', $cue->id)->exists()
            ? CueVerdict::drop(CueDropReason::BriefingMissed)
            : null;
    }
}
