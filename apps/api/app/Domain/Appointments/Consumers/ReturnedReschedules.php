<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Returned\ReturnedMessages;

/**
 * Přesun, který řemeslník zákazníkovi navrhl, padl (zákazník ho odmítl nebo nepotvrdil, řemeslník ho uvolnil) a původní
 * termín platí dál: potvrzení původního termínu, které kvůli přesunu neodešlo, vyřídí pravidlo vrácené změny
 * ({@see ReturnedMessages}, #2449). Že původní termín opravdu platí a zákazník potvrzení nemá, ověří pravidlo a modul termínu.
 *
 * Přesun, který naposledy čekal na řemeslníka, sem nepatří: požádal o něj zákazník, původní termín tedy zná, a že platí
 * dál, mu říká šablona `original_appointment_stands` (#1605); potvrzení by přišlo vedle ní podruhé.
 */
final readonly class ReturnedReschedules implements Consumer
{
    public function __construct(private ReturnedMessages $returned, private EventLog $events) {}

    public function name(): string
    {
        return 'appointments.returned_reschedules';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(AppointmentReleased::class)) {
            return;
        }
        $original = Appointment::query()->find($event->aggregateId)?->replaces_appointment_id;
        if ($original !== null && $this->awaitedCustomer($event->aggregateId)) {
            $this->returned->settle(Appointment::AGGREGATE, $original, Actor::assistant($event->companyId), $event->id);
        }
    }

    /** Čekal přesun `$rescheduleId` naposledy na zákazníka? Uvolněný termín to sám už neřekne, poslední žádost ano. */
    private function awaitedCustomer(string $rescheduleId): bool
    {
        return $this->events->latest(AppointmentRequested::class, $rescheduleId)?->payload['state'] === AppointmentState::AwaitingCustomer->value;
    }
}
