<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\CompanyDailyCards;

use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Nad denním stropem karet Hlídače ({@see DailyCards}, #248) se podnět nemyslí hned: sloučí se do večerní porady,
 * stejně jako nad stropem tahů firmy. „Zbytek jde do večerní porady“ (zakladatel 18. 11. 2026). Porada sama
 * strop nemá jako stráž, je mimo {@see CueKind::capped()}; další kartu v ní odmítne krok brány `card_cap`.
 */
final readonly class CompanyDailyCardsGuard implements CueGuard
{
    public function __construct(private Briefings $briefings, private DailyCards $cards) {}

    public function name(): string
    {
        return 'company_daily_cards';
    }

    public function kinds(): array
    {
        return CueKind::capped();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return $this->cards->full(LocalDate::fromString($cue->local_date)) ? CueVerdict::mergeInto($this->briefings->evening($now)) : null;
    }
}
