<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\ReducedMode;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapState;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use Carbon\CarbonImmutable;

/**
 * V úsporném režimu firmy podnět nevzniká. Výjimka je tvrdý strop útraty: firma je nad ním taky
 * v úsporném režimu (ADR 0042), ale podněty si drží ranní porada, která dál běží
 * ({@see SpendingCapGuard}).
 */
final readonly class ReducedModeGuard implements CueGuard
{
    public function __construct(private SpendingCap $cap) {}

    public function name(): string
    {
        return 'reduced_mode';
    }

    public function kinds(): array
    {
        return CueKind::cases();
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return Company::current()->mode === CompanyMode::Reduced && $this->cap->state($cue->company_id) !== SpendingCapState::Hard
            ? CueVerdict::drop(CueDropReason::ReducedMode)
            : null;
    }
}
