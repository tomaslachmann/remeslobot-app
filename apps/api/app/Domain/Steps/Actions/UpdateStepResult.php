<?php

namespace App\Domain\Steps\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Events\StepResultChanged;
use App\Domain\Steps\Steps;

/**
 * Doplní výsledek kroku, který pokračuje i po zápisu (odpověď zákazníkovi: zařazeno → odesláno,
 * vráceno, neodešlo; rozhodnutí zakladatele 3. 11. 2026: „Jeden krok se stavem“). Druh, den
 * ani odkazy kroku se nemění. Deník je stopa: měnit jde jen stav ({@see self::STATE}), odkaz na
 * zprávu jen doplnit, ne přepsat (`step_result_locked`). Volá ho {@see Steps::update()}.
 */
final readonly class UpdateStepResult implements Action, Free
{
    /**
     * @param  array<string, mixed>  $changes  klíče výsledku, které se přepíšou
     */
    public function __construct(public string $stepId, public array $changes) {}

    /** Klíče výsledku, které se mění se stavem. */
    public const array STATE = ['status', 'status_reason'];

    /** Odkaz, který jde jen doplnit. */
    private const string LINK = 'message_id';

    public function handle(ActionContext $context): array
    {
        $step = LockedAggregate::find(AssistantStep::class, $this->stepId);
        $result = $step->result ?? [];
        $linked = $result[self::LINK] ?? null;

        if (array_diff(array_keys($this->changes), [...self::STATE, self::LINK]) !== []
            || ($linked !== null && array_key_exists(self::LINK, $this->changes) && $this->changes[self::LINK] !== $linked)) {
            throw new Rejection('step_result_locked', 'Krok v deníku jde doplnit jen o stav, odkaz na zprávu se nepřepisuje.');
        }
        AggregateVersion::advance($step, $step->version);
        $step->fill(['result' => [...$result, ...$this->changes]])->save();
        $context->record(StepResultChanged::class, $step->id, ['proposal_id' => $step->proposal_id]);

        return ['step_id' => $step->id];
    }
}
