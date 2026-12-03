<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\RecordCost;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Costs\Cost;
use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Zapsaný náklad (`record_cost`, #1460) na kartě předání: částka a popis z uloženého nákladu. Náklad se v rozhovoru
 * nepodává blokem, takže bez věty by ho řemeslník po neúspěšném tahu zapsal znovu.
 */
final readonly class RecordCostSummary implements WriteSummary
{
    public function name(): string
    {
        return RecordCostTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        $id = $result->data['cost_id'] ?? null;
        $cost = is_string($id) ? Cost::query()->find($id) : null;
        if ($cost === null) {
            return null;
        }
        $amount = $cost->total === null || $cost->currency === null ? null : SpokenAmount::of($cost->total, $cost->currency);
        $description = $cost->description === null || trim($cost->description) === '' ? null : trim($cost->description);

        return 'Náklad je zapsaný'.($amount === null ? '' : ": {$amount}").($description === null ? '' : " ({$description})").'.';
    }
}
