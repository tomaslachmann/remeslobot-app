<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;

/**
 * Řemeslník uvolní termín čekající na zákazníka (odpověď „Uvolnit“ na otázku po lhůtě, rozhodnutí zakladatele 6).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra.
 */
final readonly class ReleaseAppointment implements ConfirmUntilGranted, ExpectsVersion
{
    public function __construct(
        public string $appointmentId,
        public ?int $expectedVersion = null,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::Release);
    }
}
