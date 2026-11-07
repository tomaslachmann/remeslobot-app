<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\CompanyDailyCap;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

final readonly class CompanyDailyCapGuard implements CueGuard
{
    public function __construct(private Briefings $briefings) {}

    public function name(): string
    {
        return 'company_daily_cap';
    }

    public function kinds(): array
    {
        return CueKind::capped();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $others = AssistantCue::query()->whereKeyNot($cue->id);

        return AssistantCue::countedTurns($others, $cue->local_date, $now) < Config::integer('assistant.cues.company_daily_turns')
            ? null
            : CueVerdict::mergeInto($this->briefings->evening($now));
    }
}
