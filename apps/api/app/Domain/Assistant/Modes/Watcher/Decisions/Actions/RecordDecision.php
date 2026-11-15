<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Modes\Watcher\Decisions\Events\DecisionRecorded;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use Illuminate\Support\Str;

/**
 * Zapíše rozhodnutí myslícího tahu (agregát rozhodnutí, ADR 0038, 0044). Tah má nejvýš jedno: druhé
 * se nezapíše a výsledek to řekne (`recorded: false`). `revisit` v téže transakci založí podnět
 * `revisit` přes {@see RecordCue}; zdrojem podnětu je tah, takže podnět je jeden na tah.
 *
 * Subjekt musí patřit firmě aktéra, jinak je příkaz odmítnutý a nezapíše se ani rozhodnutí, ani
 * podnět (`RecordCue` samo subjekt neověřuje, review #501).
 *
 * `turn_id` akce neověřuje: spoléhá na volajícího (nástroj ho bere z `ToolRun`). TODO(#1094): `finish()` tah čte,
 * ověří, že existuje ve firmě a patří subjektu.
 */
final readonly class RecordDecision implements Action, Free
{
    /**
     * @param  string|null  $revisitAt  okamžik „podívej se znovu“ (ISO 8601), jen u `revisit`
     * @param  string  $localDate  den firmy, kdy se rozhodlo (u `revisit` den, kdy přijde řada na podnět)
     */
    public function __construct(
        public string $turnId,
        public string $subjectType,
        public string $subjectId,
        public DecisionKind $kind,
        public DecisionReason $reason,
        public string $localDate,
        public ?string $revisitAt = null,
    ) {}

    /** @return array{recorded: bool, decision_id?: string} */
    public function handle(ActionContext $context): array
    {
        $subject = app(TurnSubjects::class)->get($this->subjectType);
        if (! $subject instanceof ExistingSubject || ! $subject->existsInCompany($this->subjectId)) {
            throw new Rejection('subject_not_found', 'Tenhle subjekt tu není.');
        }
        if (($this->kind === DecisionKind::Revisit) !== ($this->revisitAt !== null)) {
            throw new Rejection('revisit_mismatch', 'Čas „podívej se znovu“ patří jen k rozhodnutí revisit.');
        }
        $id = (string) Str::uuid7();
        $created = AssistantDecision::query()->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'turn_id' => $this->turnId,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'kind' => $this->kind->value,
            'reason' => $this->reason->value,
            'revisit_at' => $this->revisitAt,
            'local_date' => $this->localDate,
            'created_at' => now()->toIso8601ZuluString('microsecond'),
        ]) === 1;

        if (! $created) {
            return ['recorded' => false];
        }
        $context->record(DecisionRecorded::class, $id, [
            'target_type' => $this->subjectType,
            'target_id' => $this->subjectId,
            'kind' => $this->kind->value,
            'reason' => $this->reason->value,
        ]);
        if ($this->revisitAt !== null) {
            (new RecordCue($this->subjectType, $this->subjectId, CueKind::Revisit, $this->turnId, $this->revisitAt, $this->localDate))->handle($context);
        }

        return ['recorded' => true, 'decision_id' => $id];
    }
}
