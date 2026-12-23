<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;

/**
 * Řemeslník uvolní termín čekající na zákazníka (odpověď „Uvolnit“ na otázku po lhůtě, rozhodnutí zakladatele 6).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra. Patří do oblasti termínů ({@see InAppointmentsArea}):
 * nepotvrzený termín po lhůtě uvolní Bára sama, když to dohoda povolí (zakladatel 23. 12. 2026: „Bára sama podle
 * dohody (Doporučeno)“, #231, {@see UnconfirmedAppointments}).
 */
final readonly class ReleaseAppointment implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion, InAppointmentsArea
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
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::Release);
    }
}
