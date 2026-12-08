<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Consumers\OrphanedReschedules;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;

/**
 * Zrušení = nechci: čekající přesun se uvolní se zrušeným původním termínem (`original_cancelled`,
 * zakladatel 3. 11. 2026, bod 2). Chce-li zákazník nový čas, podrží ho znovu. Pouští ji systém
 * z logu ({@see OrphanedReschedules}), ne v transakci zrušení:
 * termíny jsou různé agregáty (ADR 0038).
 */
final readonly class ReleaseOrphanedReschedule implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $appointmentId) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, null);
        $transition = Lifecycle::transition(Command::DropReschedule, $appointment->state, $party->side($context->actor));
        $original = $appointment->replaces_appointment_id === null ? null : AggregateLookup::find(Appointment::class, $appointment->replaces_appointment_id);
        if ($original?->end_reason !== EndReason::Cancelled) {
            throw new Rejection('original_not_cancelled', 'Přesun se uvolní jen se zrušeným původním termínem.');
        }

        return AppointmentStates::apply($context, $appointment, $transition);
    }
}
