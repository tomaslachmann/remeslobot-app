<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\ClosedSubject;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Subjects\CueSubjectState;
use App\Domain\Assistant\Subjects\TurnSubjects;
use Carbon\CarbonImmutable;

/**
 * Nad uzavřeným subjektem bez otevřených dokladů není o čem přemýšlet. Stav zná subjekt
 * ({@see CueSubjectState}), stráž se podle jeho druhu nevětví.
 */
final readonly class ClosedSubjectGuard implements CueGuard
{
    public function __construct(private TurnSubjects $subjects) {}

    public function name(): string
    {
        return 'closed_subject';
    }

    public function kinds(): array
    {
        return CueKind::cases();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $subject = $this->subjects->find($cue->subject_type);

        return $subject instanceof CueSubjectState && $subject->closedWithoutOpenDocuments($cue->subject_id)
            ? CueVerdict::drop(CueDropReason::SubjectClosed)
            : null;
    }
}
