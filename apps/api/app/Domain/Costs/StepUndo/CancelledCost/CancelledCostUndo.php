<?php

namespace App\Domain\Costs\StepUndo\CancelledCost;

use App\Domain\Actions\Action;
use App\Domain\Costs\Actions\RestoreCost;
use App\Domain\Costs\Cost;
use App\Domain\Costs\StepUndo\CostStepUndo;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepChange;

/**
 * Vrácení zrušení nákladu (`cost_cancelled`) z deníku: náklad se obnoví akcí {@see RestoreCost}, i s dokladem, který
 * měl. Jde kdykoli, dokud je náklad zrušený (review PR #1702: zrušený náklad výpis ani hledání neukáže, deník je jediná
 * trvalá cesta zpět). Náklad, který už zase platí, vrátit nejde.
 */
final class CancelledCostUndo extends CostStepUndo
{
    public const string NOT_CANCELLED = 'Tenhle náklad už zase platí, není co vracet.';

    public function name(): string
    {
        return StepChange::CostCancelled->value;
    }

    protected function refusalFor(Cost $cost, AssistantStep $step): ?string
    {
        return $cost->cancelled_at === null ? self::NOT_CANCELLED : null;
    }

    public function action(AssistantStep $step): ?Action
    {
        return ($id = $this->costId($step)) === null ? null : new RestoreCost($id);
    }
}
