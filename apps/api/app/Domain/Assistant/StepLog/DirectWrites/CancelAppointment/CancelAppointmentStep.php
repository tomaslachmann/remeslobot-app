<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\CancelAppointment;

use App\Domain\Appointments\Actions\CancelMistakenAppointment;
use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Steps\StepChange;

/**
 * Zrušení termínu zapsaného omylem ({@see CancelMistakenAppointment}, #1602) jako krok v deníku: `appointment_cancelled`
 * a čas termínu. Krok nese záznam příkazu a ID termínu; zrušení jde vrátit novým zápisem termínu. Krok patří nástroji
 * {@see CancelAppointmentTool}; jeho karta se zprávou krok nemá (výsledek založení karty termín nenese), má ho karta.
 */
final class CancelAppointmentStep extends PeriodStep
{
    public function name(): string
    {
        return CancelAppointmentTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        $ended = [AppointmentState::Cancelled->value, AppointmentState::Released->value];

        return isset($data['appointment_id']) && in_array($data['state'] ?? null, $ended, true) ? StepChange::AppointmentCancelled : null;
    }
}
