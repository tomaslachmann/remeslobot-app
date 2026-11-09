<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Actions\ReleaseOrphanedReschedule;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Zrušení = nechci: když někdo zruší domluvený termín, jeho čekající přesun se uvolní s ním
 * (zakladatel 3. 11. 2026, bod 2; při zrušení řemeslníkem „Uvolnit taky“, review #185 kolo 2).
 * Uvolnění z logu, ne v transakci zrušení, je moje rozhodnutí (manažer). Otázky k přesunu pak stáhne
 * {@see StaleQuestions}. Potvrzení přesunu, které by předběhlo tenhle konzument, odmítne automat
 * (`original_cancelled`). Klíč je z ID události.
 */
final readonly class OrphanedReschedules implements Consumer
{
    public function __construct(private ConsumerActions $actions) {}

    public function name(): string
    {
        return 'appointments.orphaned_reschedules';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(AppointmentCancelled::class) || ($event->payload['reason'] ?? null) !== EndReason::Cancelled->value) {
            return;
        }
        /** @var list<string> $pending */
        $pending = Appointment::pendingRescheduleOf($event->aggregateId)->pluck('id')->all();

        foreach ($pending as $id) {
            $this->actions->run(Actor::system($event->companyId), new ReleaseOrphanedReschedule($id), "appointment:{$id}:orphaned:{$event->id}");
        }
    }
}
