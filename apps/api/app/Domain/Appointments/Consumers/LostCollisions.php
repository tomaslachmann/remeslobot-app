<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Actions\ReleaseLostHold;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Když se termín domluví, podržení, která překrývají jeho čas, prohrála srážku a uvolní se hned
 * (zakladatel 3. 11. 2026, bod 8). Z logu, ne v transakci potvrzení: termíny jsou různé
 * agregáty (ADR 0038). Klíč je z ID události.
 */
final readonly class LostCollisions implements Consumer
{
    public function __construct(
        private ConsumerActions $actions,
        private LostHolds $lostHolds,
    ) {}

    public function name(): string
    {
        return 'appointments.lost_collisions';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        $winner = $event->is(AppointmentAgreed::class) ? Appointment::query()->find($event->aggregateId) : null;
        if ($winner === null) {
            return;
        }

        foreach ($this->lostHolds->of($winner) as $id) {
            $this->actions->run(Actor::system($event->companyId), new ReleaseLostHold($id, $winner->id), "appointment:{$id}:lost:{$event->id}");
        }
    }
}
