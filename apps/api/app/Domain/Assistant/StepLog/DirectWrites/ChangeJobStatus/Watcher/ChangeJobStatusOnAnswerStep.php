<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\ChangeJobStatus\Watcher;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\ChangeJobStatus\ChangeJobStatusStep;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;

/**
 * Stav zakázky z odpovědi řemeslníka na otázku myšlení (`change_job_status_on_answer`, #1914) jako krok v deníku:
 * týž krok `job_status_changed` jako z rozhovoru ({@see ChangeJobStatusStep}), jen pod jménem varianty Hlídače. Krok
 * zapíše aktér volání, tedy ten, kdo odpověděl.
 */
final readonly class ChangeJobStatusOnAnswerStep implements DirectWriteStep
{
    public function __construct(private ChangeJobStatusStep $step) {}

    public function name(): string
    {
        return ChangeJobStatusOnAnswerTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        return $this->step->result($result, $turn);
    }
}
