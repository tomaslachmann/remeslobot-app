<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentReminded;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Room;

/**
 * Jediná připomínka zákazníkovi k termínu, který čeká na jeho potvrzení (rozhodnutí zakladatele
 * 6 v #27). Zprávu zahajuje parťák (`initiated_by = assistant`), takže ji odchozí zprávy (#36)
 * pustí jen v okně zahajovaných zpráv a nikdy 22:00–06:00; tento konzument ji jen předá hranici
 * {@see CustomerOutbox} (zápis v transakci, odeslání po commitu). Klíč je z ID události:
 * opakované zpracování druhou zprávu nepošle.
 *
 * Termín, který už nečeká na zákazníka, místnost bez zákazníka a odchozí zprávy, které ještě
 * nejsou napojené (#36), připomínku nemají.
 */
final readonly class CustomerReminders implements Consumer
{
    public function __construct(private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return 'appointments.customer_reminders';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(AppointmentReminded::class) || ! $this->outbox->available()) {
            return;
        }
        $appointment = Appointment::query()->find($event->aggregateId);
        $job = $appointment === null ? null : Job::query()->find($appointment->job_id);
        $roomId = $job === null ? null : Room::query()->where('person_id', $job->customer_person_id)->value('id');
        if ($appointment?->state !== AppointmentState::AwaitingCustomer || ! is_string($roomId)) {
            return;
        }

        $this->outbox->send(
            Actor::assistant($event->companyId),
            $roomId,
            new ReminderTemplate($appointment->days()->firstOrFail()->during(), Company::current()->timezone),
            InitiatedBy::Assistant,
            "appointment:{$appointment->id}:reminder:{$event->id}",
        );
    }
}
