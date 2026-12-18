<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\RecordCost;

use App\Domain\Assistant\StepLog\DirectWrites\CostStep;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Steps\StepChange;

/** Náklad z věty řemeslníka (`record_cost`, #1460) jako krok v deníku: `cost_recorded` za zapsaný náklad. */
final class RecordCostStep extends CostStep
{
    public function name(): string
    {
        return RecordCostTool::NAME;
    }

    protected function change(array $data): ?StepChange
    {
        return StepChange::CostRecorded;
    }
}
