<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Consumers\LostCollisions;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentCustomer;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;

/**
 * Podržení prohrálo srážku: jeho čas dostal jiný, domluvený termín, takže se uvolní hned, ne až po
 * lhůtě (`lost_collision`, zakladatel 3. 11. 2026, bod 8). Jiné časy zákazníkovi nabídne parťák
 * přes pravidlo Hlídače v samostatném ticketu; důvod v události je pro něj signál. Pouští ji
 * systém z logu ({@see LostCollisions}).
 */
final readonly class ReleaseLostHold implements Action, ConcernsCustomer, ConfirmUntilGranted
{
    public function __construct(
        public string $appointmentId,
        public string $winnerAppointmentId,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, null);
        $transition = Lifecycle::transition(Command::LoseCollision, $appointment->state, $party->side($context->actor));
        $winner = AggregateLookup::find(Appointment::class, $this->winnerAppointmentId);
        if (! in_array($appointment->id, app(LostHolds::class)->of($winner), true)) {
            throw new Rejection('collision_not_lost', 'Podržení srážku neprohrálo: jiný termín ten čas nemá domluvený.');
        }

        return AppointmentStates::apply($context, $appointment, $transition);
    }
}
