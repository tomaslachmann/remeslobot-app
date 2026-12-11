<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;

/**
 * Otázku k podržení zavřelo vrácení přiřazení (rozhodnutí manažera, #692), takže se termín čekající na
 * řemeslníka uvolní hned, s vlastním důvodem: řemeslník nic nezmeškal. Systém z logu.
 */
final readonly class ReleaseReturnedHold implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion, WithoutArea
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
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::ReleaseReturned);
    }
}
