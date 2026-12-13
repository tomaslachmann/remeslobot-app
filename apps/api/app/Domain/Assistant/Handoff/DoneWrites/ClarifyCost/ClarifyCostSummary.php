<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\ClarifyCost;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\RecordCost\CostLine;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Costs\Actions\CorrectCost;

/**
 * Upřesněný nebo opravený náklad (`clarify_cost`) na kartě předání; úprava, která nic nezměnila, větu nemá. Opravu
 * jistých údajů ({@see CorrectCost}, #1545) pozná podle kódů opravených údajů ve výsledku, upřesnění je nenese.
 */
final readonly class ClarifyCostSummary implements WriteSummary
{
    public function name(): string
    {
        return ClarifyCostTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        $line = ($result->data['unchanged'] ?? false) === true ? null : CostLine::of($result->data['cost_id'] ?? null);

        $verb = array_key_exists('fields', $result->data) ? 'opravený' : 'upřesněný';

        return $line === null ? null : "Náklad {$line} je {$verb}.";
    }
}
