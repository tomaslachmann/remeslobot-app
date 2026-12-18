<?php

namespace App\Domain\Costs\StepUndo\RecordedCost;

use App\Domain\Actions\Action;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Cost;
use App\Domain\Costs\StepUndo\CostStepUndo;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepChange;

/**
 * Vrácení zápisu nákladu (`cost_recorded`, z věty i z fotky účtenky) z deníku: náklad se zruší akcí {@see CancelCost}
 * (stav, ne smazání; fotka zůstává). Už zrušený náklad vrátit nejde. Náklad přeúčtovaný na vystaveném dokladu odmítne
 * sama akce, až tu vazbu dostane (TODO(#1464) v {@see CancelCost}).
 */
final class RecordedCostUndo extends CostStepUndo
{
    public const string ALREADY_CANCELLED = 'Tenhle náklad už je zrušený, není co vracet.';

    public function name(): string
    {
        return StepChange::CostRecorded->value;
    }

    protected function refusalFor(Cost $cost, AssistantStep $step): ?string
    {
        return $cost->cancelled_at === null ? null : self::ALREADY_CANCELLED;
    }

    public function action(AssistantStep $step): ?Action
    {
        return ($id = $this->costId($step)) === null ? null : new CancelCost($id);
    }
}
