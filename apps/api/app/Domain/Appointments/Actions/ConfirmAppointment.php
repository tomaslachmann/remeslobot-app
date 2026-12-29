<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Jobs\Job;

/**
 * Potvrdí termín za stranu, na kterou čeká; tím je domluvený. Potvrzený přesun nahradí původní domluvený termín. Parťák v rozhovoru se zákazníkem potvrzuje jen s povolením oblasti v rozsahu zákazníka termínu (pevná hranice `AssistantNeverConfirms`, strop brány #344).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra. Termín, který se kryje s jiným
 * čekajícím termínem pracovníka, parťák nepotvrdí ani s povolením ({@see CollisionGuard}): srážku
 * rozhodne řemeslník (review #348, kolo 3, B1 a L1).
 */
final readonly class ConfirmAppointment implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion, HasTargets, WithoutArea
{
    public function __construct(
        public string $appointmentId,
        public ?int $expectedVersion = null,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function jobId(): string
    {
        return AppointmentJob::ofAppointment($this->appointmentId);
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky, ke které termín patří; oblast nemá, ale karta podle cílů řekne, proč se Bára ptá. */
    public function targets(): array
    {
        return [new Target(Job::ref($this->jobId()), Relation::Subject)];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $result = AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Confirm, $appointment->state, $party->side($context->actor)));
        // Srážku aktér, který ji nerozhoduje, odmítne (`collides_with_hold`) a podržení dál čeká na řemeslníka (#352, D4,
        // místo 3). U dvou podržení a u podržení parťáka s povolením přes nabídku už je srážka v myšlení: pozdější termín
        // ji nesl v `appointment.requested` a ta budí myšlení hned (D3). Nabídku, ke které zákazník v rozhovoru řekl ano,
        // potvrzuje nástroj `confirm_offered_time` jinou akcí (`AcceptOfferedTime`) se stejnou stráží, ne touto.
        // Čte se po zápisu stavu (zámek pracovníka z hlídače částí), stejně jako u podržení a návrhu.
        app(CollisionGuard::class)->require($party, $appointment);

        return $result;
    }
}
