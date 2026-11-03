<?php

namespace App\Domain\Steps\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Events\StepResultChanged;
use App\Domain\Steps\Steps;

/**
 * Doplní výsledek kroku, který pokračuje i po zápisu (odpověď zákazníkovi: zařazeno → odesláno,
 * vráceno, neodešlo; rozhodnutí zakladatele 3. 11. 2026: „Jeden krok se stavem“). Druh, den
 * ani odkazy kroku se nemění, jen klíče výsledku `$changes`. Volá ho {@see Steps::update()}.
 */
final readonly class UpdateStepResult implements Action
{
    /**
     * @param  array<string, mixed>  $changes  klíče výsledku, které se přepíšou
     */
    public function __construct(public string $stepId, public array $changes) {}

    public function handle(ActionContext $context): array
    {
        $step = LockedAggregate::find(AssistantStep::class, $this->stepId);
        AggregateVersion::advance($step, $step->version);
        $step->fill(['result' => [...($step->result ?? []), ...$this->changes]])->save();
        $context->record(StepResultChanged::class, $step->id, ['proposal_id' => $step->proposal_id]);

        return ['step_id' => $step->id];
    }
}
