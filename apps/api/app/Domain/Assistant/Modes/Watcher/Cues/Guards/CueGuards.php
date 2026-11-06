<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards;

use App\Domain\Actions\ActionContext;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Support\Registry\NamedRegistry;
use Carbon\CarbonImmutable;

/**
 * Registr stráží podnětů (pod {@see AssistantServiceProvider::CUE_GUARDS}). Ptají se v pořadí
 * registrace a první, která podnět nepustí, rozhodne, co s ním. Platí před odesláním jobu
 * ({@see RecordCue}) i na začátku tahu ({@see TakeCues}).
 *
 * @extends NamedRegistry<CueGuard>
 */
final class CueGuards extends NamedRegistry
{
    /**
     * Pustí podnět k myšlení? Když ne, zapíše do něj verdikt stráže a událost, v transakci akce.
     */
    public function admit(AssistantCue $cue, CarbonImmutable $now, ActionContext $context): bool
    {
        foreach ($this->all() as $guard) {
            $verdict = in_array($cue->kind, $guard->kinds(), true) ? $guard->verdict($cue, $now) : null;

            if ($verdict !== null) {
                $cue->forceFill($verdict->attributes)->save();
                $context->record(CueUpdated::class, $cue->id, [
                    'target_type' => $cue->subject_type, 'target_id' => $cue->subject_id,
                    'status' => $cue->status->value, 'turn_id' => null, 'guard' => $guard->name(),
                ]);

                return false;
            }
        }

        return true;
    }

    protected function kind(): string
    {
        return 'Stráž podnětů';
    }

    protected function type(): string
    {
        return CueGuard::class;
    }
}
