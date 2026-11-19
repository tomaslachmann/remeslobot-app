<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Appointment;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\CustomerWrote\CustomerWroteRecheck;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Time\Timezone;

/**
 * Termíny, které řemeslník potvrdil a zákazník se to nedozví, protože mu mezitím napsal (#793): potvrzení
 * ({@see ConfirmationKey}) čeká ve frontě, nebo už je stažené, a přeověření `customer_wrote` ho neodešle.
 * Zakladatel 9. 11. 2026: „Bára to řekne sama (Recommended)“; 14. 11. 2026: „V tahu na novou zprávu
 * (Recommended)“. Fakt proto dostane jen tah, mezi jehož vstupy je první zpráva zákazníka po potvrzení:
 * právě ta potvrzení stáhne a na ni Bára odpovídá. Další tahy ho nedostanou, vlastní tah se nespouští.
 * Termín, který mezitím přestal být domluvený, se neříká.
 */
final readonly class UnheardConfirmations
{
    public function __construct(
        private RoomTimeline $timeline,
        private Channels $channels,
        private CustomerWroteRecheck $customerWrote,
    ) {}

    /**
     * Fakta termínů ({@see Appointment::facts()}) z potvrzení v místnosti `$roomId`, která stáhne vstup tahu.
     *
     * @param  list<string>  $inputIds  vstupy tahu
     * @return list<array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}>
     */
    public function of(string $roomId, array $inputIds, Timezone $timezone): array
    {
        if ($inputIds === []) {
            return [];
        }
        $unsent = RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)
            ->where('idempotency_key', 'like', ConfirmationKey::pattern())
            ->whereIn('status', [OutboundStatus::Queued, OutboundStatus::Withdrawn])->orderBy('created_at')->get();
        $facts = [];
        foreach ($unsent as $confirmation) {
            $appointment = $this->withdrawnBy($confirmation, $inputIds);
            if ($appointment !== null) {
                $facts[] = $appointment->facts($timezone);
            }
        }

        return $facts;
    }

    /**
     * Termín potvrzení, které zákazníkovi neodejde kvůli vstupu tahu a jehož termín pořád stojí; jinak `null`.
     *
     * @param  list<string>  $inputIds
     */
    private function withdrawnBy(RoomMessage $confirmation, array $inputIds): ?Appointment
    {
        $byCustomer = $confirmation->status === OutboundStatus::Queued || $confirmation->status_reason === $this->customerWrote->name();
        if (! $byCustomer || $this->customerWrote->stillValid($confirmation)) {
            return null;
        }
        $first = $this->timeline->inbound($confirmation->room_id, $this->channels->names(), $confirmation->id, limit: 1)[0] ?? null;
        $id = ConfirmationKey::appointmentId((string) $confirmation->idempotency_key);
        $appointment = $first !== null && in_array($first->id, $inputIds, true) && $id !== null ? Appointment::query()->find($id) : null;

        return $appointment?->standsAgreed() === true ? $appointment : null;
    }
}
