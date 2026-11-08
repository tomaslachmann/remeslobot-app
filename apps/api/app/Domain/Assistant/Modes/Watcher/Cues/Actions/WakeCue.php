<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\RunAssistantTurn;
use Illuminate\Support\Facades\Bus;

/** Zařadí zralé podněty subjektu jediným jobem, pod stejným zámkem jako zápis a převzetí. */
final readonly class WakeCue implements Action, Free
{
    /** Hned z konzumenta se posuzuje jen právě přijatá událost. */
    public function __construct(public string $cueId, public bool $immediate = false) {}

    public function handle(ActionContext $context): array
    {
        CueGuards::lockCompany($context);
        $cue = AggregateLookup::find(AssistantCue::class, $this->cueId);
        $now = now()->toImmutable();
        $ready = AssistantCue::awaitingTurn($cue->subject_type, $cue->subject_id, $now)->whereNull('wake_requested_at');

        if (! (clone $ready)->whereKey($cue->id)->exists()) {
            return ['queued' => false];
        }

        $ready = $this->immediate ? $ready->whereKey($cue->id) : $ready;
        $queued = false;
        $guards = app(CueGuards::class);

        // Jako TakeCues: přetlak nejdřív odloží nejnovější podněty.
        foreach ($ready->orderByDesc('due_at')->orderByDesc('id')->get() as $waiting) {
            if ($guards->admit($waiting, $now, $context)) {
                $waiting->wake_requested_at = $now;
                $waiting->save();
                $queued = true;
            }
        }

        if ($queued) {
            // Databázová fronta je na stejném spojení. Značka a job se commitnou spolu.
            Bus::dispatch(new RunAssistantTurn($context->companyId(), $cue->subject_type, $cue->subject_id, AssistantMode::Watcher));
        }

        return ['queued' => $queued];
    }
}
