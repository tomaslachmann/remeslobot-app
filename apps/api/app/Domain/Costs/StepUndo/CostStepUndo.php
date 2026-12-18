<?php

namespace App\Domain\Costs\StepUndo;

use App\Domain\Costs\Cost;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Undo\StepUndo;

/**
 * Společný základ vrácení kroků nákladu z deníku (#1549, story #65 UC-5): krok nese `cost_id` (#1546) a varianta
 * rozhoduje podle toho, jak je náklad zapsaný teď. Náklad, který už není, vrátit nejde.
 */
abstract class CostStepUndo implements StepUndo
{
    public const string GONE = 'Tenhle náklad už tu není, vrátit ho nejde.';

    /** Proč krok vrátit nejde podle nákladu `$cost`, nebo `null`, když jde. */
    abstract protected function refusalFor(Cost $cost, AssistantStep $step): ?string;

    /**
     * Náklady kroků se čtou jedním dotazem. Krok bez nákladu nebo s nákladem, který už není, vrátit nejde.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, string|null>
     */
    final public function refusals(array $steps): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (AssistantStep $step) => $this->costId($step), $steps))));
        $costs = [];
        foreach ($ids === [] ? [] : Cost::query()->whereIn('id', $ids)->get(['id', 'file_id', 'cancelled_at']) as $cost) {
            $costs[$cost->id] = $cost;
        }
        $refusals = [];
        $present = [];
        foreach ($steps as $step) {
            if (($costs[$this->costId($step) ?? ''] ?? null) === null) {
                $refusals[$step->id] = self::GONE;
            } else {
                $present[] = $step;
            }
        }

        return $refusals + $this->refusalsFor($present, $costs);
    }

    /**
     * Odmítnutí kroků, jejichž náklad existuje (`$costs` podle ID nákladu). Výchozí je rozhodnutí z nákladu samotného;
     * varianta, která potřebuje další data, je přečte tady najednou pro všechny kroky.
     *
     * @param  list<AssistantStep>  $steps
     * @param  array<string, Cost>  $costs
     * @return array<string, string|null>
     */
    protected function refusalsFor(array $steps, array $costs): array
    {
        $refusals = [];
        foreach ($steps as $step) {
            $refusals[$step->id] = $this->refusalFor($costs[$this->costId($step) ?? ''], $step);
        }

        return $refusals;
    }

    /** `cost_id` kroku; `null`, když ho krok nenese. */
    protected function costId(AssistantStep $step): ?string
    {
        $id = $step->result['cost_id'] ?? null;

        return is_string($id) ? $id : null;
    }
}
