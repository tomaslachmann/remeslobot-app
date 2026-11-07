<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\IneligibleSubject;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Subjects\CueSubjectState;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use Carbon\CarbonImmutable;

final readonly class IneligibleSubjectGuard implements CueGuard
{
    public function __construct(private TurnSubjects $subjects) {}

    public function name(): string
    {
        return 'ineligible_subject';
    }

    public function kinds(): array
    {
        return CueKind::cases();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        if (Company::current()->mode === CompanyMode::Reduced) {
            return CueVerdict::drop(CueDropReason::ReducedMode);
        }

        $subject = $this->subjects->find($cue->subject_type);

        return $subject instanceof CueSubjectState && $subject->closedWithoutOpenDocuments($cue->subject_id)
            ? CueVerdict::drop(CueDropReason::SubjectClosed)
            : null;
    }
}
