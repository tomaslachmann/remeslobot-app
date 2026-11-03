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
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Jediná připomínka zákazníkovi k termínu, který čeká na jeho potvrzení (rozhodnutí zakladatele
 * 6 v #27). Zprávu zahajuje parťák (`initiated_by = assistant`), takže ji odchozí zprávy (#36)
 * pustí jen v okně zahajovaných zpráv a nikdy 22:00–06:00; tento konzument ji jen předá hranici
 * {@see CustomerOutbox} (zápis v transakci, odeslání po commitu). Klíč je z ID události:
 * opakované zpracování druhou zprávu nepošle.
 *
 * Termín, který už nečeká na zákazníka nebo jehož lhůta uplynula, a místnost bez zákazníka
 * připomínku nemají. Dokud nejsou napojené odchozí zprávy (#36), konzument připomínku
 * nespotřebuje: selže a firma se odloží (ADR 0038, #128), takže se připomínka po napojení
 * přehraje (`events:retry`) a neztratí se. Po sloučení #186 je port zapojený trvale a tahle
 * větev zmizí.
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
        if (! $event->is(AppointmentReminded::class)) {
            return;
        }
        if (! $this->outbox->available()) {
            throw new RuntimeException('Odchozí zprávy (#36) nejsou napojené, připomínka termínu počká.');
        }
        $appointment = Appointment::query()->find($event->aggregateId);
        $job = $appointment === null ? null : Job::query()->find($appointment->job_id);
        $roomId = $job === null ? null : Room::query()->where('person_id', $job->customer_person_id)->value('id');
        $expired = $appointment?->hold_expires_at === null || $appointment->hold_expires_at <= CarbonImmutable::now();
        if ($appointment?->state !== AppointmentState::AwaitingCustomer || $expired || ! is_string($roomId)) {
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
