<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\RecordCost;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;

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
        $line = CostLine::of($result->data['cost_id'] ?? null);

        return $line === null ? null : "Náklad je zapsaný: {$line}.";
    }
}
