<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Support\Database\TransactionLock;
use App\Support\Registry\NamedRegistry;
use Carbon\CarbonImmutable;

/**
 * Registr stráží podnětů (pod {@see WatcherServiceProvider::CUE_GUARDS}). Ptají se v pořadí
 * registrace a první, která podnět nepustí, rozhodne, co s ním. Platí před odesláním jobu
 * ({@see RecordCue}) i na začátku tahu ({@see TakeCues}).
 *
 * @extends NamedRegistry<CueGuard>
 */
final class CueGuards extends NamedRegistry
{
    /** Stejné pořadí zámků při zápisu i začátku tahu, ještě před zámky řádků podnětů. */
    public static function lockCompany(ActionContext $context): void
    {
        TransactionLock::acquire('assistant_cue_admission', $context->companyId());
    }

    /**
     * Pustí podnět k myšlení? Když ne, zapíše do něj verdikt stráže a událost, v transakci akce.
     *
     * @throws Rejection
     */
    public function admit(AssistantCue $cue, CarbonImmutable $now, ActionContext $context): bool
    {
        foreach ($this->all() as $guard) {
            $verdict = in_array($cue->kind, $guard->kinds(), true) ? $guard->verdict($cue, $now) : null;

            if ($verdict !== null) {
                $verdict->apply($cue, $context);
                $context->record(CueUpdated::class, $cue->id, [
                    'target_type' => $cue->subject_type, 'target_id' => $cue->subject_id,
                    'status' => $cue->status->value, 'turn_id' => null, 'guard' => $guard->name(),
                    'drop_reason' => $cue->drop_reason?->value, 'merged_into' => $cue->merged_into,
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
