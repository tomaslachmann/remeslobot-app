<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\ClarifyCost;

use App\Domain\Assistant\StepLog\DirectWrites\CostStep;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Costs\Actions\ClarifyCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Steps\StepChange;

/**
 * Úprava nákladu z věty řemeslníka (`clarify_cost`, #504, #1545) jako krok v deníku: `cost_clarified` za doplněné
 * nejasné údaje ({@see ClarifyCost}), `cost_corrected` za opravu jistých ({@see CorrectCost}, výsledek nese `fields`),
 * i přeřazení na jinou zakázku, až ho nástroj dostane (#1462). Úprava na tytéž hodnoty (`unchanged`) krok nemá.
 */
final class ClarifyCostStep extends CostStep
{
    public function name(): string
    {
        return ClarifyCostTool::NAME;
    }

    protected function change(array $data): ?StepChange
    {
        if (($data['unchanged'] ?? false) === true) {
            return null;
        }

        return array_key_exists('fields', $data) ? StepChange::CostCorrected : StepChange::CostClarified;
    }
}
