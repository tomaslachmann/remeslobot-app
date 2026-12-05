<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\CancelMistakenAppointment;

use App\Domain\Appointments\Actions\CancelMistakenAppointment;
use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Steps\StepChange;

/**
 * Zrušení termínu zapsaného omylem ({@see CancelMistakenAppointment}, #1602) jako krok v deníku: `appointment_cancelled`
 * a čas termínu. Krok nese záznam příkazu a ID termínu. Krok patří nástroji {@see CancelMistakenAppointmentTool};
 * zrušení se zprávou je karta a krok v deníku nemá, má ho karta.
 */
final class CancelMistakenAppointmentStep extends PeriodStep
{
    public function name(): string
    {
        return CancelMistakenAppointmentTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        $ended = [AppointmentState::Cancelled->value, AppointmentState::Released->value];

        return isset($data['appointment_id']) && in_array($data['state'] ?? null, $ended, true) ? StepChange::AppointmentCancelled : null;
    }
}
