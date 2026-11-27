<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\BusyTime;

use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Steps\StepChange;

/**
 * Zápis obsazeného času (`record_busy_time`, #313) jako krok v deníku: `busy_time_recorded` a od–do. Důvod obsazení se
 * nikam nezapisuje, tedy ani sem.
 */
final class BusyTimeStep extends PeriodStep
{
    public function name(): string
    {
        return RecordBusyTimeTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        return isset($data['busy_time_id']) ? StepChange::BusyTimeRecorded : null;
    }
}
