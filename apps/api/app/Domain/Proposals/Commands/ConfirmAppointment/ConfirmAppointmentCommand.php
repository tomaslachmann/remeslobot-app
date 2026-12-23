<?php

namespace App\Domain\Proposals\Commands\ConfirmAppointment;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\OffersAutonomy;

/**
 * Řemeslník potvrdil podržení, na které se ho Bára zeptala, nebo přijal návrh řešení srážky: dřívější podržení potvrdí za
 * něj. S dohodou o termínech by se neptala (podržení by hned domluvila), proto karta nabízí „příště se neptat“ (#488).
 */
final readonly class ConfirmAppointmentCommand extends AppointmentCommand implements ChainableCommand, OffersAutonomy
{
    public function name(): string
    {
        return 'confirm_appointment';
    }

    public function offeredAutonomy(array $input): array
    {
        return ['area' => 'appointments', 'topic' => null];
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new ConfirmAppointment($appointmentId, $version);
    }
}
