<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\CancelCost;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\RecordCost\CostLine;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RestoreCost;

/** Zrušený nebo obnovený náklad (`cancel_cost`, #1460) na kartě předání; příkaz, který nic nezměnil, větu nemá. */
final readonly class CancelCostSummary implements WriteSummary
{
    public function name(): string
    {
        return CancelCostTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        $verb = match ($result->data['outcome'] ?? null) {
            CancelCost::CANCELLED => 'zrušený',
            RestoreCost::RESTORED => 'obnovený',
            default => null,
        };
        $line = CostLine::of($result->data['cost_id'] ?? null);

        return $verb === null || $line === null ? null : "Náklad {$line} je {$verb}.";
    }
}
