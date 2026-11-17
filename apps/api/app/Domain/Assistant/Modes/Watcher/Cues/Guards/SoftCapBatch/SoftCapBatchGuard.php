<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SoftCapBatch;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use Carbon\CarbonImmutable;

/**
 * Nad měkkým stropem útraty se podněty `event` slévají do dávek po 30 minutách na subjekt (#196, #1137:
 * „podnět `event` se zařadí s `due_at` = teď + 30 min“). Jiné druhy dávka neodkládá: porada, budík
 * i návrat běží v čase (rozhodnutí orchestrátora v review #1165). Tvrdý strop hlídá `SpendingCapGuard`.
 */
final readonly class SoftCapBatchGuard implements CueGuard
{
    public function __construct(private SpendingCap $cap) {}

    public function name(): string
    {
        return 'soft_cap_batch';
    }

    public function kinds(): array
    {
        return [CueKind::Event];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        return $this->cap->state($cue->company_id) === SpendingCapState::Soft ? CueVerdict::batch($cue, $now) : null;
    }
}
