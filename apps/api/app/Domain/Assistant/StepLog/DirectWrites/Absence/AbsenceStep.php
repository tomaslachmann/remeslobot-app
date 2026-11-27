<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\Absence;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Calendar\Entries\Absence\AbsenceEntries;
use App\Domain\Company\Company;
use App\Domain\Steps\StepChange;
use App\Support\Time\IsoTimeRange;

/**
 * Zápis nepřítomnosti (`record_absence`, #314) jako krok v deníku: co (`absence_recorded`) a od–do (`period`: půlnoc
 * prvního dne až půlnoc dne návratu v pásmu firmy). Důvod se nikam nezapisuje, tedy ani sem.
 */
final readonly class AbsenceStep implements DirectWriteStep
{
    public function __construct(private AbsenceEntries $entries) {}

    public function name(): string
    {
        return RecordAbsenceTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        $id = $result->data['absence_id'] ?? null;
        $during = is_string($id) ? $this->entries->during($id) : null;

        return $during === null ? null : [
            'change' => StepChange::AbsenceRecorded->value,
            'period' => IsoTimeRange::toFieldsIn($during, Company::current()->timezone),
        ];
    }
}
