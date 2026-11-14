<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentHoldExpiring;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use Carbon\CarbonImmutable;

/**
 * Jediná připomínka zákazníkovi k termínu, který čeká na jeho potvrzení (rozhodnutí zakladatele
 * 6 v #27), na událost `appointment.hold_expiring`. Je dočasná: připomínku převezme myšlení
 * parťáka (#231, „Sloučit, natvrdo jen dočasně“), do té doby se chování nemění. Zprávu zahajuje parťák (`initiated_by = assistant`), takže na ni odchozí zprávy
 * (#36) uplatní strop zahajovaných zpráv, tiché hodiny, pevnou hranici i oznámení AI; tento
 * konzument ji jen předá trvale zapojené hranici {@see CustomerOutbox} (zápis v transakci,
 * odeslání po commitu). Čas a lhůtu vybere z termínu do tvrzení šablony ({@see AppointmentTime}, #215). Klíč je z ID události: opakované zpracování druhou zprávu nepošle.
 *
 * Termín, který už nečeká na zákazníka nebo jehož lhůta uplynula, a místnost bez zákazníka
 * připomínku nemají. Odmítnutí hranicí je výsledek, ne výjimka: konzument ho nechá být a firmu
 * neodloží (ADR 0038).
 */
final readonly class CustomerReminders implements Consumer
{
    public function __construct(private CustomerOutbox $outbox, private MessageTemplates $templates) {}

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
        if (! $event->is(AppointmentHoldExpiring::class)) {
            return;
        }
        $appointment = Appointment::query()->find($event->aggregateId);
        $roomId = $appointment === null ? null : JobCustomerRoom::of($appointment->job_id);
        $expired = $appointment?->hold_expires_at === null || $appointment->hold_expires_at <= CarbonImmutable::now();
        if ($appointment?->state !== AppointmentState::AwaitingCustomer || $expired || $roomId === null) {
            return;
        }

        $this->outbox->send(
            Actor::assistant($event->companyId),
            $roomId,
            $this->templates->render(ReminderTemplate::NAME, AppointmentTime::in(Company::current()->timezone, $appointment->startsAt(), $appointment->hold_expires_at)),
            InitiatedBy::Assistant,
            "appointment:{$appointment->id}:reminder:{$event->id}",
        );
    }
}
