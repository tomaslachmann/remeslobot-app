<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Consumers\LostCollisions;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;

/**
 * Podržení prohrálo srážku, takže se uvolní hned, ne až po lhůtě (`lost_collision`, zakladatel
 * 3. 11. 2026, bod 8): jeho čas dostal jiný, domluvený termín (systém z logu, {@see LostCollisions}),
 * nebo srážku s čekající nabídkou rozhodl řemeslník odpovědí na otázku srážky
 * (odložený příkaz `release_lost_collision`; rozhodnutí manažera z „proste idealni asistent“). Kdy
 * podržení prohrálo, říká {@see LostHolds::lostTo()}. Jiné časy zákazníkovi nabídne parťák
 * v myslícím tahu (ADR 0044); událost s tímto důvodem pro něj bude podnět.
 * TODO(#222): `Cueing` na `appointment.*` zavede podnět z této události.
 */
final readonly class ReleaseLostHold implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion
{
    public function __construct(
        public string $appointmentId,
        public string $winnerAppointmentId,
        public ?int $expectedVersion = null,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $transition = Lifecycle::transition(Command::LoseCollision, $appointment->state, $party->side($context->actor));
        $winner = AggregateLookup::find(Appointment::class, $this->winnerAppointmentId);
        if (! app(LostHolds::class)->lostTo($appointment, $winner, $party)) {
            throw new Rejection('collision_not_lost', 'Podržení srážku neprohrálo: jiný termín ten čas nemá domluvený ani o něm nerozhodl řemeslník.');
        }

        return AppointmentStates::apply($context, $appointment, $transition);
    }
}
