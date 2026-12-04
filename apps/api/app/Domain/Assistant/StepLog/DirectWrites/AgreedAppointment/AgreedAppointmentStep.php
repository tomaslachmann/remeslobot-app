<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\AgreedAppointment;

use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Steps\StepChange;

/**
 * Zápis termínu domluveného mimo aplikaci ({@see RecordAgreedAppointment}, #1598) jako krok v deníku:
 * `appointment_agreed` a čas termínu od začátku první části do konce poslední. Krok nese záznam příkazu a jeho výsledek
 * ID termínu, takže zápis jde vrátit zrušením termínu (omyl, #1602). Krok patří nástroji {@see RecordAgreedAppointmentTool}
 * (#1599), který akci volá z věty řemeslníka.
 */
final class AgreedAppointmentStep extends PeriodStep
{
    public function name(): string
    {
        return RecordAgreedAppointmentTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        return isset($data['appointment_id']) ? StepChange::AppointmentAgreed : null;
    }
}
