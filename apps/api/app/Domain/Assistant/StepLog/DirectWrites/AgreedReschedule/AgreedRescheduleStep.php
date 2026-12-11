<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\AgreedReschedule;

use App\Domain\Appointments\Actions\RecordAgreedReschedule;
use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Steps\StepChange;

/**
 * Přesun domluvený mimo aplikaci ({@see RecordAgreedReschedule}, #1913) jako krok v deníku: `appointment_moved`, nový
 * čas termínu (`period`) a původní (`previous_period`), ať deník přesun odliší od nově zapsaného domluveného termínu
 * (review #1929 L1). Krok nese záznam příkazu a ID termínu v novém čase. Krok patří nástroji {@see RecordAgreedRescheduleTool}.
 */
final class AgreedRescheduleStep extends PeriodStep
{
    public function name(): string
    {
        return RecordAgreedRescheduleTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        return isset($data['appointment_id']) ? StepChange::AppointmentMoved : null;
    }
}
