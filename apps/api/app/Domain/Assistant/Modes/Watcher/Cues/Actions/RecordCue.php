<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueRecorded;
use Illuminate\Support\Str;

/**
 * Založí podnět (agregát podnět, ADR 0038). Tentýž zdroj podruhé nic nezapíše (UNIQUE, ADR 0044):
 * výsledek `created = false` říká volajícímu, že tah už spustil někdo před ním.
 *
 * TODO(#223), TODO(#224): `kind` a stav s druhou hodnotou enum, `Field::oneOf` a test proti CHECK.
 */
final readonly class RecordCue implements Action, Free
{
    public function __construct(
        public string $subjectType,
        public string $subjectId,
        public string $kind,
        public string $sourceRef,
        public string $dueAt,
        public string $localDate,
    ) {}

    public function handle(ActionContext $context): array
    {
        $id = (string) Str::uuid7();
        // `insertOrIgnore` obchází `$dateFormat` modelu: bez řetězce by se mikrosekundy ztratily.
        $now = now()->toIso8601ZuluString('microsecond');
        $created = AssistantCue::query()->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'kind' => $this->kind,
            'source_ref' => $this->sourceRef,
            'due_at' => $this->dueAt,
            'status' => AssistantCue::STATUS_PENDING,
            'local_date' => $this->localDate,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;

        if (! $created) {
            return ['created' => false];
        }
        $context->record(CueRecorded::class, $id, ['target_type' => $this->subjectType, 'target_id' => $this->subjectId, 'kind' => $this->kind]);

        return ['created' => true, 'cue_id' => $id];
    }
}
