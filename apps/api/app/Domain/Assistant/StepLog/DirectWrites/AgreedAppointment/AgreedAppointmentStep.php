<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\AgreedAppointment;

use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Steps\StepChange;

/**
 * Zápis termínu domluveného mimo aplikaci ({@see RecordAgreedAppointment}, #1598) jako krok v deníku:
 * `appointment_agreed` a čas termínu od začátku první části do konce poslední. Krok nese záznam příkazu a jeho výsledek
 * ID termínu, takže zápis jde vrátit zrušením termínu (omyl, #1602).
 *
 * TODO(#1599): nástroj, který akci zavolá z věty řemeslníka, ponese tohle jméno (nebo ho sem přenese ze své konstanty).
 */
final class AgreedAppointmentStep extends PeriodStep
{
    public const string TOOL = 'record_agreed_appointment';

    public function name(): string
    {
        return self::TOOL;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        return isset($data['appointment_id']) ? StepChange::AppointmentAgreed : null;
    }
}
