<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Jobs\Job;

/**
 * Termín z příkazu pod zámkem řádku a aktér, který s ním jedná. Cizí termín (jiná firma,
 * nebo zakázka jiného zákazníka u odkazu) je 404 dřív, než se ověří verze.
 */
final class AppointmentAccess
{
    /** @return array{Appointment, Party} */
    public static function locked(ActionContext $context, string $appointmentId, ?int $version): array
    {
        $appointment = LockedAggregate::find(Appointment::class, $appointmentId);
        $party = app(Parties::class)->of($context->actor);
        $party->authorize($context->actor, AggregateLookup::find(Job::class, $appointment->job_id));
        if ($version !== null) {
            AggregateVersion::expect($appointment, $version);
        }

        return [$appointment, $party];
    }

    /**
     * Příkaz, o kterém celý rozhoduje automat (potvrdit, odmítnout, uvolnit, zrušit).
     *
     * @return array{appointment_id: string, state: string, version: int}
     *
     * @throws Rejection
     */
    public static function transition(ActionContext $context, string $appointmentId, ?int $version, Command $command): array
    {
        [$appointment, $party] = self::locked($context, $appointmentId, $version);

        return AppointmentStates::apply($context, $appointment, Lifecycle::transition($command, $appointment->state, $party->side($context->actor)));
    }
}
