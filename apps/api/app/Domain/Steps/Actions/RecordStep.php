<?php

namespace App\Domain\Steps\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Events\StepRecorded;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Zapíše krok do deníku (agregát krok, ADR 0038). Den kroku je den firmy v okamžiku zápisu
 * a později se nemění. Volá ho {@see Steps::record()}.
 */
final readonly class RecordStep implements Action, Free
{
    /**
     * @param  array<string, mixed>|null  $result  výsledek příkazu (výsledek `Actions::run`, důvod odmítnutí)
     */
    public function __construct(
        public StepKind $kind,
        public ?string $proposalId = null,
        public ?string $deferredCommand = null,
        public ?array $result = null,
        public ?string $actionInvocationId = null,
        public ?string $turnId = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        $company = Company::query()->findOrFail($context->companyId());
        $step = AssistantStep::query()->create([
            'kind' => $this->kind,
            'proposal_id' => $this->proposalId,
            'deferred_command' => $this->deferredCommand,
            'result' => $this->result,
            'action_invocation_id' => $this->actionInvocationId,
            'turn_id' => $this->turnId,
            'local_date' => (string) $company->timezone->localDate(now()),
        ]);
        $context->record(StepRecorded::class, $step->id, [
            'kind' => $this->kind->value,
            'proposal_id' => $this->proposalId,
            'action_invocation_id' => $this->actionInvocationId,
        ]);

        return ['step_id' => $step->id, 'local_date' => $step->local_date];
    }
}
