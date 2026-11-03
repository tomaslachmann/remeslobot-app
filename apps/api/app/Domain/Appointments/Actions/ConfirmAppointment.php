<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;

/**
 * Potvrdí termín za stranu, na kterou čeká; tím je domluvený. Potvrzený přesun nahradí původní domluvený termín. Parťák nepotvrzuje nikdy (pevná hranice `AssistantNeverConfirms`).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra.
 */
final readonly class ConfirmAppointment implements ConfirmUntilGranted, ExpectsVersion
{
    public function __construct(
        public string $appointmentId,
        public ?int $expectedVersion = null,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::Confirm);
    }
}
