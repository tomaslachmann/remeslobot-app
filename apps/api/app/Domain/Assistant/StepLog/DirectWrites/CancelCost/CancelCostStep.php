<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\CancelCost;

use App\Domain\Assistant\StepLog\DirectWrites\CostStep;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RestoreCost;
use App\Domain\Steps\StepChange;

/**
 * Zrušení a obnovení nákladu (`cancel_cost`, #1544) jako krok v deníku: `cost_cancelled` a `cost_restored` podle
 * `outcome` výsledku ({@see CancelCost}, {@see RestoreCost}). Už zrušený či nezrušený náklad (`unchanged`) krok nemá.
 */
final class CancelCostStep extends CostStep
{
    private const array CHANGES = [CancelCost::CANCELLED => StepChange::CostCancelled, RestoreCost::RESTORED => StepChange::CostRestored];

    public function name(): string
    {
        return CancelCostTool::NAME;
    }

    protected function change(array $data): ?StepChange
    {
        $outcome = $data['outcome'] ?? null;

        return is_string($outcome) ? self::CHANGES[$outcome] ?? null : null;
    }
}
