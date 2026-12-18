<?php

namespace App\Domain\Costs\StepUndo;

use App\Domain\Costs\Cost;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Undo\StepUndo;
use LogicException;

/**
 * Společný základ vrácení kroků nákladu z deníku (#1549, story #65 UC-5): krok nese `cost_id` (#1546) a varianta
 * rozhoduje podle toho, jak je náklad zapsaný teď. Náklad, který už není, vrátit nejde.
 */
abstract class CostStepUndo implements StepUndo
{
    public const string GONE = 'Tenhle náklad už tu není, vrátit ho nejde.';

    /** Proč krok vrátit nejde podle nákladu `$cost`, nebo `null`, když jde. */
    abstract protected function refusalFor(Cost $cost, AssistantStep $step): ?string;

    final public function refusal(AssistantStep $step): ?string
    {
        $cost = $this->cost($step);

        return $cost === null ? self::GONE : $this->refusalFor($cost, $step);
    }

    /** Náklad, kterého se krok týká, jak je zapsaný teď; `null`, když krok náklad nenese nebo ten už není. */
    protected function cost(AssistantStep $step): ?Cost
    {
        $id = $step->result['cost_id'] ?? null;

        return is_string($id) ? Cost::query()->find($id, ['id', 'file_id', 'cancelled_at']) : null;
    }

    /** `cost_id` kroku; volá se až po {@see refusal()}, které krok bez nákladu odmítne. */
    protected function costId(AssistantStep $step): string
    {
        $id = $step->result['cost_id'] ?? null;

        return is_string($id) ? $id : throw new LogicException('Krok nákladu bez cost_id.');
    }
}
