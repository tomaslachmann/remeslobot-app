<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SubjectDailyCap;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Nad jedním člověkem se parťák sám zamyslí jen tolikrát denně (`assistant.cues.subject_daily_turns`,
 * rozhodnutí zakladatele 5. 11. 2026). Nad strop přemýšlí dál, jen po dávkách: nic se neztratí.
 */
final readonly class SubjectDailyCapGuard implements CueGuard
{
    public function name(): string
    {
        return 'subject_daily_cap';
    }

    public function kinds(): array
    {
        return CueKind::capped();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $others = AssistantCue::query()
            ->where('subject_type', $cue->subject_type)
            ->where('subject_id', $cue->subject_id)
            ->whereKeyNot($cue->id);

        return AssistantCue::countedTurns($others, $cue->local_date, $now) < Config::integer('assistant.cues.subject_daily_turns')
            ? null
            : CueVerdict::batch($cue, $now);
    }
}
