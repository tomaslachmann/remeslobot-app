<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;

/**
 * Potvrdí termín za stranu, na kterou čeká; tím je domluvený. Potvrzený přesun nahradí původní domluvený termín. Parťák v rozhovoru se zákazníkem potvrzuje jen s povolením oblasti v rozsahu zákazníka termínu (pevná hranice `AssistantNeverConfirms`, strop brány #344).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra. Termín, který se kryje s jiným
 * čekajícím termínem pracovníka, parťák nepotvrdí ani s povolením ({@see CollisionGuard}): srážku
 * rozhodne řemeslník (review #348, kolo 3, B1 a L1).
 */
final readonly class ConfirmAppointment implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion
{
    public function __construct(
        public string $appointmentId,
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
        $result = AppointmentStates::apply($context, $appointment, Lifecycle::transition(Command::Confirm, $appointment->state, $party->side($context->actor)));
        // TODO(#352): srážku parťák s povolením neodmítne, ale navrhne řemeslníkovi řešení.
        // Čte se po zápisu stavu (zámek pracovníka z hlídače částí), stejně jako u podržení a návrhu.
        app(CollisionGuard::class)->require($party, $appointment);

        return $result;
    }
}
