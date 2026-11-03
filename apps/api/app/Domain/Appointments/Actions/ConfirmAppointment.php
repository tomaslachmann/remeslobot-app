<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;

/**
 * Potvrdí termín za stranu, na kterou čeká; tím je domluvený. Potvrzený přesun nahradí původní domluvený termín. Parťák v rozhovoru se zákazníkem potvrzuje jen s povolením oblasti v rozsahu zákazníka termínu (pevná hranice `AssistantNeverConfirms`, strop brány #344).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra.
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
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::Confirm);
    }
}
