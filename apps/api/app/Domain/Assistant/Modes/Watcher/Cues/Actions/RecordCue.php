<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueRecorded;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use Illuminate\Support\Str;

/**
 * Založí podnět (agregát podnět, ADR 0038). Tentýž zdroj podruhé nic nezapíše (UNIQUE, ADR 0044).
 * Výsledek `wake` říká volajícímu, jestli má poslat myslící tah: podnět, který budí hned, a jen když
 * ho pustily stráže ({@see CueGuards}). Tentýž zdroj podruhé nebudí, tah už spustil někdo před ním.
 */
final readonly class RecordCue implements Action, Free
{
    /**
     * @param  string  $localDate  den firmy, kdy na podnět přijde řada: do něj se počítá strop tahů
     */
    public function __construct(
        public string $subjectType,
        public string $subjectId,
        public CueKind $kind,
        public string $sourceRef,
        public string $dueAt,
        public string $localDate,
    ) {}

    /** @return array{created: bool, wake: bool, cue_id?: string} */
    public function handle(ActionContext $context): array
    {
        CueGuards::lockCompany($context);
        $id = (string) Str::uuid7();
        // `insertOrIgnore` obchází `$dateFormat` modelu: bez řetězce by se mikrosekundy ztratily.
        $now = now()->toIso8601ZuluString('microsecond');
        $created = AssistantCue::query()->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'kind' => $this->kind->value,
            'source_ref' => $this->sourceRef,
            'due_at' => $this->dueAt,
            'status' => CueStatus::Pending->value,
            'local_date' => $this->localDate,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;

        if (! $created) {
            return ['created' => false, 'wake' => false];
        }
        $context->record(CueRecorded::class, $id, ['target_type' => $this->subjectType, 'target_id' => $this->subjectId, 'kind' => $this->kind->value]);

        return ['created' => true, 'cue_id' => $id, 'wake' => $this->wakes($id, $context)];
    }

    /** @throws Rejection */
    private function wakes(string $id, ActionContext $context): bool
    {
        return in_array($this->kind, CueKind::wakingAtOnce(), true)
            && app(CueGuards::class)->admit(AssistantCue::query()->findOrFail($id), now()->toImmutable(), $context);
    }
}
