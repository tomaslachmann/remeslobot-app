<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\ChangeJobStatus;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\ChangeJobStatus\ChangeJobStatusTool;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Steps\StepChange;

/**
 * Stav zakázky z věty řemeslníka (`change_job_status`, #1574, story #55 UC-4) jako krok v deníku: `job_status_changed`
 * za každou provedenou změnu ({@see OverrideJobStatus} vrací `status`). Uzavření i vrácení omylu jsou dva kroky, v deníku
 * zůstane obojí (zakladatel 25. 11. 2026). Důvod ani poznámku krok nenese.
 */
final class ChangeJobStatusStep implements DirectWriteStep
{
    public function name(): string
    {
        return ChangeJobStatusTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        return isset($result->data['status']) ? ['change' => StepChange::JobStatusChanged->value] : null;
    }
}
