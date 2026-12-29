<?php

namespace App\Domain\Proposals\Commands\ReleaseAppointment;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Proposals\Commands\ActsUnderAgreement;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Authorization\TypeAuthorization;

/** Řemeslník odpověděl „Uvolnit“ na otázku po lhůtě: termín čekající na zákazníka se uvolní. */
final readonly class ReleaseAppointmentCommand extends AppointmentCommand implements ActsUnderAgreement, ChainableCommand
{
    public function name(): string
    {
        return 'release_appointment';
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new ReleaseAppointment($appointmentId, $version);
    }

    /** O uvolnění po lhůtě rozhoduje dohoda o termínech ({@see UnconfirmedAppointments}). */
    public function acts(array $input, Proposal $proposal): ?array
    {
        /** @var array{appointment_id: string, version: int} $input ověřený vstup */
        $act = app(TypeAuthorization::class)->actOf($this->action($input['appointment_id'], $input['version'], []));

        return $act === null ? null : [$act];
    }
}
