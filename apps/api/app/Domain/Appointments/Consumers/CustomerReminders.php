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

/**
 * Jediná připomínka zákazníkovi k termínu, který čeká na jeho potvrzení (rozhodnutí zakladatele
 * 6 v #27). Zprávu zahajuje parťák (`initiated_by = assistant`), takže na ni odchozí zprávy
 * (#36) uplatní strop zahajovaných zpráv, tiché hodiny, pevnou hranici i oznámení AI; tento
 * konzument ji jen předá trvale zapojené hranici {@see CustomerOutbox} (zápis v transakci,
 * odeslání po commitu). Klíč je z ID události: opakované zpracování druhou zprávu nepošle.
 *
 * Termín, který už nečeká na zákazníka nebo jehož lhůta uplynula, a místnost bez zákazníka
 * připomínku nemají. Odmítnutí hranicí je výsledek, ne výjimka: konzument ho nechá být a firmu
 * neodloží (ADR 0038).
 */
final readonly class CustomerReminders implements Consumer
{
    public function __construct(private CustomerOutbox $outbox) {}

    /** Začátek klíče připomínky termínu; podle něj ji najde i posun lhůty ({@see ReminderValidity}). */
    public static function key(string $appointmentId): string
    {
        return "appointment:{$appointmentId}:reminder";
    }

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
            new ReminderTemplate($appointment->days()->firstOrFail()->during(), Company::current()->timezone, $appointment->hold_expires_at),
            InitiatedBy::Assistant,
            self::key($appointment->id).":{$event->id}",
        );
    }
}
