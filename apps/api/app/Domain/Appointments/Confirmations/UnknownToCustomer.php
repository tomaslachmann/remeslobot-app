<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Actions\CancelMistakenAppointment;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Support\Str;

/**
 * Jediná definice „termín jde zrušit bez zprávy zákazníkovi“ pro {@see CancelMistakenAppointment} (#1602, review #1792
 * S1 a 2. kolo L2). Model to netvrdí, doloží se to ze záznamů. Projde jen jedno ze dvou:
 *
 * - (a) zákazník o termínu z aplikace nic nemá: domluvený termín zapsaný mimo aplikaci ({@see AgreedOutsideApp}) jedním
 *   zápisem (nový čas, ne dřívější nabídka zapsaná jako domluvená cestou `offered()` v {@see RecordAgreedAppointment};
 *   pozná se podle toho, že termín vznikl týmž příkazem jako domluva), a k termínu neodešla ani se nechystá žádná zpráva
 *   s jeho ID v klíči (připomínka den předem `TomorrowConfirmOffer`, potvrzení, „pořád čeká“; {@see AppointmentMessageKey});
 * - (b) zákazníkovi teď není kudy napsat ({@see ReachableRoom}): zprávu o zrušení stejně dostat nemůže, ať o termínu ví,
 *   nebo ne. Řemeslník mu pak dá vědět sám (text pro model to říká).
 */
final readonly class UnknownToCustomer
{
    public function __construct(private AgreedOutsideApp $outsideApp, private ReachableRoom $reachable, private EventLog $events) {}

    /** Jde termín `$appointment` zrušit bez zprávy? */
    public function of(Appointment $appointment): bool
    {
        $customer = JobCustomer::of($appointment->job_id);

        return $this->reachable->of($customer) === null
            || ($appointment->state === AppointmentState::Agreed && $this->outsideApp->of($appointment->id) && $this->recordedAtOnce($appointment->id) && ! $this->messaged($customer, $appointment->id));
    }

    /** Vznikl termín týmž příkazem, který ho zapsal jako domluvený (ne dřívější nabídka)? */
    private function recordedAtOnce(string $appointmentId): bool
    {
        $id = Str::lower($appointmentId);
        $requested = $this->events->latest(AppointmentRequested::class, $id);
        $agreed = $this->events->latest(AppointmentAgreed::class, $id);

        return $requested !== null && $agreed !== null && $requested->causationId === $agreed->causationId;
    }

    /** Je v místnosti zákazníka (i spojené) odchozí zpráva v jakémkoli stavu, jejíž klíč nese ID termínu? */
    private function messaged(string $customerId, string $appointmentId): bool
    {
        $room = RoomCustomer::roomIdOfPerson($customerId);
        if ($room === null) {
            return false;
        }
        $id = Str::lower($appointmentId);
        $keys = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->where('direction', MessageDirection::Outbound)
            ->where('idempotency_key', 'like', '%'.$id.'%')->pluck('idempotency_key');

        return $keys->contains(fn (?string $key): bool => in_array($id, array_map(fn (?string $found) => Str::lower((string) $found), [
            AppointmentMessageKey::appointmentOf((string) $key), AppointmentMessageKey::awaitingOf((string) $key)[0] ?? null, AppointmentMessageKey::releasedOf((string) $key),
        ]), true));
    }
}
