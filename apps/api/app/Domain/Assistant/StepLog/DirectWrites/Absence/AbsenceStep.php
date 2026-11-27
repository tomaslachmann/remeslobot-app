<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\Absence;

use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Steps\StepChange;

/**
 * Zápis nepřítomnosti (`record_absence`, #314) jako krok v deníku: `absence_recorded` a od–do (půlnoc prvního dne až
 * půlnoc dne návratu v pásmu firmy). Důvod se nikam nezapisuje, tedy ani sem.
 */
final class AbsenceStep extends PeriodStep
{
    public function name(): string
    {
        return RecordAbsenceTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        return isset($data['absence_id']) ? StepChange::AbsenceRecorded : null;
    }
}
