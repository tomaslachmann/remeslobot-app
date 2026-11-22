<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use Illuminate\Support\Facades\Bus;

/**
 * Zařadí zralé podněty subjektu jediným jobem, pod stejným zámkem jako zápis a převzetí. Plánovač
 * nebudí subjekt, jehož poslední tah `watcher` selhal dřív, než podněty zabral, dokud jeho řetěz může
 * žít ({@see AssistantTurns::retrying()}, {@see RecoverAssistantTurn::chainSeconds()}, #1093).
 */
final readonly class WakeCue implements Action, Free
{
    /** Hned z konzumenta se posuzuje jen právě přijatá událost. */
    public function __construct(public string $cueId, public bool $immediate = false) {}

    public function handle(ActionContext $context): array
    {
        CueGuards::lockCompany($context);
        $cue = AggregateLookup::find(AssistantCue::class, $this->cueId);
        $now = now()->toImmutable();
        $ready = AssistantCue::awaitingWake($cue->subject_type, $cue->subject_id, $now);

        if (! (clone $ready)->whereKey($cue->id)->exists()) {
            return ['queued' => false];
        }
        $guards = app(CueGuards::class);
        if (! $this->immediate && app(AssistantTurns::class)->retrying($context->companyId(), $cue->subject_type, $cue->subject_id, AssistantMode::Watcher, RecoverAssistantTurn::chainSeconds())) {
            // Plánovač nebudí podnět, který poslední tah nezabral, dokud jeho řetěz jobů může žít: ten ho
            // zkouší po kolech se stropem, ten platí pro podnět. Značka odloží další kontrolu jako u
            // zařazeného jobu. Po okně řetězu plánovač začne nový řetěz od kola 0; nový podnět
            // z konzumenta (`immediate`) začne od nuly hned. Stráže rozhodnou i tak: co nepustí, nečeká na řetěz, takže
            // závěrečná kontrola srážky dá oznámení i během obnovy selhaného tahu (#352, review #1345, L3).
            foreach ((clone $ready)->orderByDesc('due_at')->orderByDesc('id')->get() as $waiting) {
                $guards->admit($waiting, $now, $context);
            }
            $ready->update(['wake_requested_at' => $now]);

            return ['queued' => false];
        }

        $ready = $this->immediate ? $ready->whereKey($cue->id) : $ready;
        $queued = false;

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

    /**
     * Po založení podnětu ({@see RecordCue}) ho probudí, když ho stráže pustily (`wake`): jediné místo pro
     * konzumenta událostí i pro nástroje, které podnět zakládají.
     */
    public static function afterRecord(Actions $actions, Actor $actor, Result $recorded): void
    {
        $cueId = $recorded->data['cue_id'] ?? null;
        if (($recorded->data['wake'] ?? false) === true && is_string($cueId)) {
            $actions->run($actor, new self($cueId, immediate: true));
        }
    }
}
