<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\Held;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\LostCollisions;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSide;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Podržení, které čeká na řemeslníka: čas dostane potvrzením za řemeslníka (`confirm_appointment`). Prohraje ho s vítězem, který se
 * domluví, samo (systém ho uvolní jako prohranou srážku, {@see LostCollisions}); s vítězem, který jen dál
 * čeká na zákazníka, ho uvolní krok `release_lost_collision`.
 */
final readonly class HeldSide implements CollisionSide
{
    public function name(): string
    {
        return AppointmentState::AwaitingTradesman->value;
    }

    public function wins(Appointment $appointment): array
    {
        return [new CommandCall('confirm_appointment', ['appointment_id' => $appointment->id, 'version' => $appointment->version])];
    }

    public function loses(Appointment $appointment, Appointment $winner, bool $winnerAgreed): array
    {
        return $winnerAgreed ? [] : [new CommandCall('release_lost_collision', [
            'appointment_id' => $appointment->id,
            'version' => $appointment->version,
            'winner_appointment_id' => $winner->id,
        ])];
    }
}
