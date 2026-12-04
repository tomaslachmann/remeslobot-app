<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use Illuminate\Support\Str;

/**
 * Jediná definice „termín je domluvený mimo aplikaci“ (#1598): poslední `appointment.agreed` termínu nese
 * `agreed_outside_app` ({@see RecordAgreedAppointment}). Zákazník termín zná, potvrzení mu nepatří: nepošle ho kód
 * (`CustomerConfirmations`) ani myšlení šablonou (`AppointmentConfirmedOffer`), a složka myšlení ho u změny ukáže
 * (`AppointmentChanges`).
 */
final readonly class AgreedOutsideApp
{
    public function __construct(private EventLog $events) {}

    /** Je termín `$appointmentId` domluvený mimo aplikaci? Podle jeho posledního `appointment.agreed`. */
    public function of(string $appointmentId): bool
    {
        $agreed = $this->events->latest(AppointmentAgreed::class, Str::lower($appointmentId));

        return $agreed !== null && self::marks($agreed);
    }

    /** Nese událost `$event` domluvu mimo aplikaci? Starší `appointment.agreed` pole nemá: domluva v aplikaci. */
    public static function marks(StoredEvent $event): bool
    {
        return $event->is(AppointmentAgreed::class) && ($event->payload[AppointmentAgreed::OUTSIDE_APP] ?? false) === true;
    }
}
