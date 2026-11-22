<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Time\TimeRange;
use Illuminate\Support\Str;

/**
 * Uvolněný termín z tvrzení `appointment` omluv ({@see ApologyTwoSlotsTemplate}, {@see ApologyNoSlotsTemplate}, #231
 * část 4): budoucí termín zákazníka subjektu tahu ({@see SubjectAppointment}), který nevyšel kvůli řemeslníkovi.
 * Omluva patří jen k podržení, které řemeslník nepotvrdil do lhůty (`expired`), a k podržení, které prohrálo srážku
 * (`lost_collision`, #231: „Prohraná srážka: termín uvolněn hned, šablona se 2 sloty“). Co ukončil zákazník sám
 * (odmítl, stáhl, nepotvrdil), omluvu nedostane, a uvolněná žádost o přesun taky ne: původní termín platí dál a omluva
 * by zákazníkovi řekla, že nevyšel (moje rozhodnutí, implementace). Omluvu k témuž termínu zákazník dostane nejvýš
 * jednou, ať s časy, nebo bez nich; pozná se podle klíče zprávy ({@see AppointmentMessageKey::released()}). Omluva,
 * kterou přeověření stáhlo, protože nabízený čas mezitím obsadili ({@see Rechecks::withoutStale()}), se nepočítá: nová
 * s jinými časy odejít smí (review #1349 S2).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class ReleasedAppointment
{
    public const string NOT_RELEASED = 'Termín %s není budoucí termín tohoto zákazníka, který nevyšel kvůli řemeslníkovi (nepotvrzené podržení nebo prohraná srážka); nic neodešlo.';

    public const string ALREADY = 'Omluvu k termínu %s už zákazník má; nic neodešlo.';

    /** Proč termín skončil, když se za něj zákazníkovi omlouvá. */
    private const array APOLOGIZED = [EndReason::Expired, EndReason::LostCollision];

    public function __construct(private SubjectAppointment $appointments) {}

    /**
     * Uvolněný termín `$id` zákazníka z ohniska `$focus`, za který se mu omluvit, nebo proč ne (text pro model).
     *
     * @param  Focus  $focus
     */
    public function find(string $id, array $focus): Appointment|string
    {
        $appointment = $this->appointments->find($id, $focus);
        if ($appointment === null || $appointment->state !== AppointmentState::Released || ! in_array($appointment->end_reason, self::APOLOGIZED, true) || $appointment->replaces_appointment_id !== null) {
            return sprintf(self::NOT_RELEASED, $id);
        }
        // Bez místnosti zákazníka nástroj nabídku nevolá (`NO_CUSTOMER` dřív).
        $room = $focus['room_id'];

        return $room !== null && $this->apologized($room, $appointment->id) ? sprintf(self::ALREADY, $id) : $appointment;
    }

    /**
     * Klíč omluvy s ID termínu a s časy `$slots`, které omluva nabízí (přeověří je před odesláním).
     *
     * @param  array<string, string>  $ids
     * @param  list<TimeRange>  $slots
     */
    public function key(array $ids, string $key, array $slots = []): string
    {
        return AppointmentMessageKey::released($key, $ids['appointment'] ?? '', $slots);
    }

    /**
     * Termín z ID tvrzení bez ověření subjektu (jen pro klíč zprávy; tvrzení ověří {@see self::find()}).
     *
     * @param  array<string, string>  $ids
     */
    public function byId(array $ids): ?Appointment
    {
        $id = $ids['appointment'] ?? '';

        return Str::isUuid($id) ? Appointment::query()->find($id) : null;
    }

    /** Je v místnosti `$roomId` (i spojené) omluva k termínu `$appointmentId` v jakémkoli stavu, kromě stažené jako neplatné? */
    private function apologized(string $roomId, string $appointmentId): bool
    {
        $keys = app(Rechecks::class)->withoutStale(RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('direction', MessageDirection::Outbound)
            ->whereIn('template', [ApologyTwoSlotsTemplate::NAME, ApologyNoSlotsTemplate::NAME]))->pluck('idempotency_key');

        return $keys->contains(fn (?string $key): bool => Str::lower((string) AppointmentMessageKey::releasedOf((string) $key)) === Str::lower($appointmentId));
    }
}
