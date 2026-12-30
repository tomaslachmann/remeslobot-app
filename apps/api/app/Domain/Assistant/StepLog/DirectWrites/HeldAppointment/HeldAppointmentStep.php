<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\HeldAppointment;

use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Steps\StepChange;

/**
 * Rovnou domluvený termín z podržení v rozhovoru se zákazníkem ({@see HoldAppointment} s povolením oblasti termínů,
 * #1790) jako krok v deníku: `appointment_agreed` a čas termínu od začátku první části do konce poslední. Rozhodnutí
 * zakladatele 5. 12. 2026 (doslova): „bara ma podrzet termin a potvrdit sama a remeslnik az pozdeji to kdyztak zrusit“.
 * Podržení, které čeká na řemeslníka (bez povolení, srážka), krok nemá: řemeslník o něm rozhoduje na kartě. Krok nese
 * záznam příkazu a jeho výsledek ID termínu, takže termín jde dohledat a zrušit.
 */
final class HeldAppointmentStep extends PeriodStep
{
    public function name(): string
    {
        return CreateAppointmentTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        return ($data['state'] ?? null) === AppointmentState::Agreed->value ? StepChange::AppointmentAgreed : null;
    }
}
