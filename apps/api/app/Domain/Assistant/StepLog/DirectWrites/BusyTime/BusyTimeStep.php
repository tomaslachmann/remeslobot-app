<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\BusyTime;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Calendar\Entries\BusyTime\BusyTimeEntries;
use App\Domain\Company\Company;
use App\Domain\Steps\StepChange;
use App\Support\Time\IsoTimeRange;

/**
 * Zápis obsazeného času (`record_busy_time`, #313) jako krok v deníku: co (`busy_time_recorded`) a od–do (`period`,
 * v pásmu firmy). Důvod obsazení se nikam nezapisuje, tedy ani sem.
 */
final readonly class BusyTimeStep implements DirectWriteStep
{
    public function __construct(private BusyTimeEntries $entries) {}

    public function name(): string
    {
        return RecordBusyTimeTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        $id = $result->data['busy_time_id'] ?? null;
        $during = is_string($id) ? $this->entries->during($id) : null;

        return $during === null ? null : [
            'change' => StepChange::BusyTimeRecorded->value,
            'period' => IsoTimeRange::toFieldsIn($during, Company::current()->timezone),
        ];
    }
}
