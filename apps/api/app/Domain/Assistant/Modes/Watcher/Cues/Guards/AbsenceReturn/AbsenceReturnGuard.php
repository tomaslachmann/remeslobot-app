<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\AbsenceReturn;

use App\Domain\Assistant\Modes\Watcher\Cues\AbsenceReturn\AbsenceReturnCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Calendar\Entries\Absence\AbsenceEntries;
use Carbon\CarbonImmutable;

/**
 * Podnět dne návratu ({@see AbsenceReturnCues}) pustí k myšlení, jen když se řemeslník opravdu vrací: nepřítomnost byla
 * ukončena dřív nebo zrušena (žádné shrnutí navíc), nebo na ni navazuje další a skutečný návrat je až její konec (#1610).
 * Ostatních podnětů se netýká.
 */
final readonly class AbsenceReturnGuard implements CueGuard
{
    public function __construct(private AbsenceEntries $absences) {}

    public function name(): string
    {
        return 'absence_return';
    }

    public function kinds(): array
    {
        return [CueKind::Timer];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $absenceId = AbsenceReturnCues::absenceId($cue->source_ref);

        return $absenceId !== null && ! $this->absences->returnsOnItsDay($absenceId) ? CueVerdict::drop(CueDropReason::AbsenceNotEnding) : null;
    }
}
