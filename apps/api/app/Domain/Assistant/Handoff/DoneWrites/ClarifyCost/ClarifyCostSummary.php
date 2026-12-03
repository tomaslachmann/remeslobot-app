<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\ClarifyCost;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\RecordCost\CostLine;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;

/** Upřesněný náklad (`clarify_cost`) na kartě předání; upřesnění, které nic nezměnilo, větu nemá. */
final readonly class ClarifyCostSummary implements WriteSummary
{
    public function name(): string
    {
        return ClarifyCostTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        $line = ($result->data['unchanged'] ?? false) === true ? null : CostLine::of($result->data['cost_id'] ?? null);

        return $line === null ? null : "Náklad {$line} je upřesněný.";
    }
}
