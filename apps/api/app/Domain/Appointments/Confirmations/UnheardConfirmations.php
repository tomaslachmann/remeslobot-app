<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\CustomerWrote\CustomerWroteRecheck;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Termíny, které řemeslník potvrdil a zákazník se to nedozvěděl, protože mu mezitím napsal (#793): potvrzení
 * ({@see AppointmentConfirmedTemplate}) čeká ve frontě, nebo už je stažené, a přeověření `customer_wrote` ho
 * neodešle. Zakladatel 9. 11. 2026: „Bára to řekne sama (Recommended)“; 14. 11. 2026: „V tahu na novou zprávu
 * (Recommended)“. Fakt dostane každý tah na novou zprávu, dokud zákazník termín neslyšel (rozhodnutí manažera
 * z review #1238). Když ho Bára ve zprávě neřekne, pošle ho po ní šablona znovu (zakladatel 19. 11. 2026:
 * „Pojistka šablonou“, `CustomerConfirmations`). Termín, který přestal být domluvený, se neříká.
 */
final readonly class UnheardConfirmations
{
    public function __construct(private CustomerWroteRecheck $customerWrote) {}

    /**
     * Fakta termínů ({@see Appointment::facts()}), které zákazník v místnosti `$roomId` neslyšel.
     *
     * @return list<array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}>
     */
    public function of(string $roomId, Timezone $timezone): array
    {
        return array_map(fn (Appointment $appointment): array => $appointment->facts($timezone), $this->appointments($roomId));
    }

    /**
     * Termíny, které zákazník v místnosti `$roomId` neslyšel, každý jednou.
     *
     * @return list<Appointment>
     */
    public function appointments(string $roomId): array
    {
        $unsent = RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)
            ->where('template', AppointmentConfirmedTemplate::NAME)
            ->whereIn('status', [OutboundStatus::Queued, OutboundStatus::Withdrawn])->orderBy('created_at')->get();
        $appointments = [];
        foreach ($unsent as $confirmation) {
            $appointment = $this->unheard($confirmation);
            if ($appointment !== null) {
                $appointments[$appointment->id] = $appointment;
            }
        }

        return array_values($appointments);
    }

    /**
     * Termín potvrzení, které zákazníkovi kvůli jeho zprávě neodejde, zákazník termín jinak neslyšel a pořád stojí;
     * jinak `null`. Zprávu po souhlasu „Poslat i tak?“ počítá přeověření samo od `confirmed_at`.
     */
    private function unheard(RoomMessage $confirmation): ?Appointment
    {
        $byCustomer = $confirmation->status === OutboundStatus::Queued || $confirmation->status_reason === $this->customerWrote->name();
        $id = ConfirmationKey::appointmentId((string) $confirmation->idempotency_key);
        if (! $byCustomer || $id === null || $this->customerWrote->stillValid($confirmation) || $this->told($confirmation, $id) || $this->resent($confirmation, $id) || $this->awaitsCard($confirmation->room_id, $id)) {
            return null;
        }
        $appointment = Appointment::query()->find($id);

        return $appointment?->standsAgreed() === true ? $appointment : null;
    }

    /**
     * Odešla zákazníkovi po potvrzení odpověď (nebo odchází: čeká ve frontě), která mu termín řekla tvrzením
     * `appointment`? Pozná se ze strukturovaných tvrzení zprávy, ne z jejího textu. Vrácená nebo stažená se nepočítá.
     * UUID v tvrzeních ukládají odchozí zprávy malými písmeny ({@see JsonObjects::canonicalUuids()}).
     * Termín řekla i šablona k termínu, kterou zákazníkovi zahájilo myšlení (připomenutí, potvrzení): její klíč nese ID
     * termínu ({@see AppointmentMessageKey}) a text den a čas, takže po ní pojistka čas znovu neposílá a zákazník ho
     * nedostane dvakrát po sobě (review #1261 L3).
     * Zprávu, kterou řemeslník napsal sám („Píšu sám“), pozná jen podle tvrzení, která nemá: čas pak Bára
     * řekne znovu (vědomý okraj z review #1238).
     *
     * TODO(#258): odpověď vyslovená v hovoru nejde přes odchozí zprávy a tvrzení nenese; až ji zápis hovoru do
     * místnosti uloží, musí nést i tvrzení, jinak Bára termín zopakuje.
     */
    private function told(RoomMessage $confirmation, string $appointmentId): bool
    {
        $claimed = $this->after($confirmation)
            ->whereJsonContains('claims', [['kind' => AppointmentClaim::NAME, 'appointment_id' => Str::lower($appointmentId)]])
            ->exists();

        return $claimed || $this->after($confirmation)->pluck('idempotency_key')->contains(fn (mixed $key): bool => is_string($key) && AppointmentMessageKey::appointmentId($key) === Str::lower($appointmentId));
    }

    /** Odchází po tomhle potvrzení k témuž termínu jiné (pojistka po Bářině zprávě), které se nevrátilo ani nestáhlo? */
    private function resent(RoomMessage $confirmation, string $appointmentId): bool
    {
        $keys = $this->after($confirmation)->where('template', AppointmentConfirmedTemplate::NAME)->pluck('idempotency_key');

        return $keys->contains(fn (mixed $key): bool => is_string($key) && ConfirmationKey::appointmentId($key) === $appointmentId);
    }

    /**
     * Čeká u řemeslníka karta s odpovědí, která termín říká tvrzením (odpověď bez povolení oblasti)? Zákazníkovi
     * ho řekne schválení; do té doby se fakt nenabízí, aby Bára nezaložila druhou kartu (review #1238). Karta
     * s nabídkou zrušení čeká taky; kartu mohl založit tah nad místností, která se mezitím sloučila.
     */
    private function awaitsCard(string $roomId, string $appointmentId): bool
    {
        return RoomSubject::openIn($roomId)
            ->whereJsonContains('payload->command->input->reply->claims', [['kind' => AppointmentClaim::NAME, 'appointment_id' => $appointmentId]])
            ->exists();
    }

    /**
     * Odchozí zprávy místnosti po potvrzení `$confirmation` (bez něj), které odešly nebo odcházejí.
     *
     * @return Builder<RoomMessage>
     */
    private function after(RoomMessage $confirmation): Builder
    {
        return RoomMessage::kept()->where('room_id', $confirmation->room_id)
            ->whereKeyNot($confirmation->id)
            ->whereRaw('created_at >= (select created_at from room_messages where id = ?)', [$confirmation->id]);
    }
}
