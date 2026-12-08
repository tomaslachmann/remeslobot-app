<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;

/**
 * Strana, na kterou termín čeká, ho odmítne; termín se uvolní (u přesunu původní domluvený platí dál).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra.
 */
final readonly class DeclineAppointment implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion, WithoutArea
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

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::Decline);
    }
}
