<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\Offered;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSide;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Nabídka nebo přesun řemeslníka, který čeká na zákazníka: čas drží dál, potvrdit ho za zákazníka nejde, takže
 * jako vítěz nemá žádný krok. Prohraje ho stažením nabídky (`release_appointment`) až po krocích vítěze: po
 * domluvě vítěze ji zákazník přijmout nemůže (domluvené časy pracovníka se nepřekrývají), takže selhání stažení
 * nikoho nenechá bez termínu (#352, D7).
 */
final readonly class OfferedSide implements CollisionSide
{
    public function name(): string
    {
        return AppointmentState::AwaitingCustomer->value;
    }

    public function wins(Appointment $appointment): array
    {
        return [];
    }

    public function loses(Appointment $appointment, Appointment $winner, bool $winnerAgreed): array
    {
        return [new CommandCall('release_appointment', ['appointment_id' => $appointment->id, 'version' => $appointment->version])];
    }
}
