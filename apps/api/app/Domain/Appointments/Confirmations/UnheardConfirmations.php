<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\CustomerWrote\CustomerWroteRecheck;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;
use App\Support\Time\Timezone;
use Illuminate\Support\Str;

/**
 * Termíny, které řemeslník potvrdil a zákazník se to nedozvěděl, protože mu mezitím napsal (#793): potvrzení
 * ({@see AppointmentConfirmedTemplate}) čeká ve frontě, nebo už je stažené, a přeověření `customer_wrote` ho
 * neodešle. Zakladatel 9. 11. 2026: „Bára to řekne sama (Recommended)“; 14. 11. 2026: „V tahu na novou zprávu
 * (Recommended)“. Fakt dostane každý tah na novou zprávu, dokud zákazníkovi neodejde odpověď, která mu termín
 * řekla tvrzením `appointment` (rozhodnutí manažera z review #1238: jinak by se ztratil, když ho Bára vynechá,
 * kontrola odpověď zamítne nebo tah spadne). Vlastní tah se nespouští. Termín, který přestal být domluvený,
 * se neříká.
 */
final readonly class UnheardConfirmations
{
    public function __construct(private CustomerWroteRecheck $customerWrote) {}

    /**
     * Fakta termínů ({@see Appointment::facts()}) z potvrzení v místnosti `$roomId`, která zákazník neslyšel.
     *
     * @return list<array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}>
     */
    public function of(string $roomId, Timezone $timezone): array
    {
        $unsent = RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)
            ->where('template', AppointmentConfirmedTemplate::NAME)
            ->whereIn('status', [OutboundStatus::Queued, OutboundStatus::Withdrawn])->orderBy('created_at')->get();
        $facts = [];
        foreach ($unsent as $confirmation) {
            $appointment = $this->unheard($confirmation);
            if ($appointment !== null) {
                $facts[] = $appointment->facts($timezone);
            }
        }

        return $facts;
    }

    /**
     * Termín potvrzení, které zákazníkovi kvůli jeho zprávě neodejde, Bára mu ho ještě neřekla a pořád stojí;
     * jinak `null`. Zprávu po souhlasu „Poslat i tak?“ počítá přeověření samo od `confirmed_at`.
     */
    private function unheard(RoomMessage $confirmation): ?Appointment
    {
        $byCustomer = $confirmation->status === OutboundStatus::Queued || $confirmation->status_reason === $this->customerWrote->name();
        $id = ConfirmationKey::appointmentId((string) $confirmation->idempotency_key);
        if (! $byCustomer || $id === null || $this->customerWrote->stillValid($confirmation) || $this->told($confirmation, $id)) {
            return null;
        }
        $appointment = Appointment::query()->find($id);

        return $appointment?->standsAgreed() === true ? $appointment : null;
    }

    /**
     * Odešla zákazníkovi po potvrzení odpověď (nebo odchází: čeká ve frontě), která mu termín řekla tvrzením
     * `appointment`? Pozná se ze strukturovaných tvrzení zprávy, ne z jejího textu. Vrácená nebo stažená se nepočítá.
     * UUID v tvrzeních ukládají odchozí zprávy malými písmeny ({@see JsonObjects::canonicalUuids()}).
     * Zprávu, kterou řemeslník napsal sám („Píšu sám“), pozná jen podle tvrzení, která nemá: čas pak Bára
     * řekne znovu (vědomý okraj z review #1238).
     *
     * TODO(#258): odpověď vyslovená v hovoru nejde přes odchozí zprávy a tvrzení nenese; až ji zápis hovoru do
     * místnosti uloží, musí nést i tvrzení, jinak Bára termín zopakuje.
     */
    private function told(RoomMessage $confirmation, string $appointmentId): bool
    {
        return RoomMessage::query()->where('room_id', $confirmation->room_id)->where('direction', MessageDirection::Outbound)
            ->whereNotIn('status', OutboundStatus::dropped())
            ->whereRaw('created_at >= (select created_at from room_messages where id = ?)', [$confirmation->id])
            ->whereJsonContains('claims', [['kind' => AppointmentClaim::NAME, 'appointment_id' => Str::lower($appointmentId)]])
            ->exists();
    }
}
