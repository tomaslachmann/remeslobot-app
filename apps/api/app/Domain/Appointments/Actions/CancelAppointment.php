<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Lifecycle\Command;

/**
 * Kterákoli strana zruší domluvený termín; zákazník přes odkaz kdykoli (rozhodnutí zakladatele 4, v pilotu bez storno pravidel).
 * Zákazník tím stáhne i vlastní čekající žádost (termín se uvolní, `withdrawn`).
 * Co aktér smí, rozhodne stavový automat podle strany aktéra.
 */
final readonly class CancelAppointment implements Action
{
    public function __construct(
        public string $appointmentId,
        public ?int $expectedVersion = null,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return AppointmentAccess::transition($context, $this->appointmentId, $this->expectedVersion, Command::Cancel);
    }
}
