<?php

namespace App\Domain\Appointments\Rechecks\StillAwaiting;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;

/**
 * Zpráva z myšlení k termínu, který na někoho čekal (připomínka potvrzení zákazníkovi, „pořád ověřuju“, #231), čeká
 * na odeslání (tiché hodiny, okno na vrácení) a termín mezitím na tu stranu přestal čekat: zákazník ho potvrdil,
 * řemeslník ho potvrdil nebo zamítl, termín se uvolnil, nebo se termín změnil (jiný čas i se stejnou stranou, kolo tam
 * a zpět, nová lhůta). Zákazníkovi by přišla věta, která už neplatí, proto neodejde. Stranu a verzi termínu nese klíč
 * zprávy ({@see AppointmentMessageKey::awaiting()}); ostatních zpráv se to netýká.
 */
final readonly class StillAwaitingRecheck implements Recheck
{
    public function name(): string
    {
        return 'appointment_not_awaiting';
    }

    /** Věta o termínu, který už na tu stranu nečeká, neplatí ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function stillValid(RoomMessage $message): bool
    {
        $awaiting = AppointmentMessageKey::awaitingOf((string) $message->idempotency_key);
        if ($awaiting === null) {
            return true;
        }
        [$appointmentId, $side, $version] = $awaiting;
        $appointment = Appointment::query()->find($appointmentId);

        return $appointment?->state === $side->awaiting() && $appointment->version === $version;
    }
}
