<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Actions\CancelMistakenAppointment;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\JobCustomer;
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
 *   pozná se podle toho, že termín vznikl týmž příkazem jako domluva), a žádná zpráva, která zákazníkovi zůstala, mu
 *   termín neřekla ({@see ToldCustomer}: Bářina odpověď s tvrzením termínu, připomínka den předem, potvrzení…). Přesun
 *   (`replaces_appointment_id`) zapsaný mimo aplikaci vznikne s domluvou týmž příkazem, ale zákazník může znát termín,
 *   který nahradil: totéž proto platí pro každý termín v řetězu nahrazení až k prvnímu (review #1929 B1);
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
            || ($appointment->state === AppointmentState::Agreed && $this->neverTold($customer, $appointment));
    }

    /** Nemá zákazník z aplikace nic o termínu ani o žádném, který termín přesunem nahradil? */
    private function neverTold(string $customerId, Appointment $appointment): bool
    {
        for ($current = $appointment; $current !== null; $current = $current->replaces_appointment_id === null ? null : Appointment::query()->find($current->replaces_appointment_id)) {
            if (! $this->outsideApp->of($current->id) || ! $this->recordedAtOnce($current->id) || $this->messaged($customerId, $current->id)) {
                return false;
            }
        }

        return true;
    }

    /** Vznikl termín týmž příkazem, který ho zapsal jako domluvený (ne dřívější nabídka)? */
    private function recordedAtOnce(string $appointmentId): bool
    {
        $id = Str::lower($appointmentId);
        $requested = $this->events->latest(AppointmentRequested::class, $id);
        $agreed = $this->events->latest(AppointmentAgreed::class, $id);

        return $requested !== null && $agreed !== null && $requested->causationId === $agreed->causationId;
    }

    /** Řekla zákazníkovi termín zpráva v jeho místnosti (i spojené), která mu zůstala ({@see RoomMessage::kept()})? */
    private function messaged(string $customerId, string $appointmentId): bool
    {
        $room = RoomCustomer::roomIdOfPerson($customerId);

        return $room !== null && ToldCustomer::in(RoomMessage::kept()->whereIn('room_id', RoomRedirect::merged($room)), $appointmentId);
    }
}
