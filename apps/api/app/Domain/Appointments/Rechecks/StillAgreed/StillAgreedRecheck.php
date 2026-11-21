<?php

namespace App\Domain\Appointments\Rechecks\StillAgreed;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;

/**
 * Potvrzení termínu čeká na odeslání (okno na vrácení, tiché hodiny) a termín mezitím skončil
 * (zrušený, nahrazený přesunem), nebo se o něm jedná znovu (čekající přesun): zákazníkovi by přišel
 * čas, který už neplatí nebo možná platit nebude. Zpráva neodejde (#673). Totéž platí pro zprávu k termínu, kterou
 * zahajuje myšlení (připomenutí domluveného termínu, {@see AppointmentMessageKey}, #227). Ostatních zpráv se to netýká.
 */
final readonly class StillAgreedRecheck implements Recheck
{
    public function name(): string
    {
        return 'appointment_not_agreed';
    }

    /** Termín, který neplatí, se nepotvrdí ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function stillValid(RoomMessage $message): bool
    {
        $key = (string) $message->idempotency_key;
        $appointmentId = ConfirmationKey::appointmentId($key) ?? AppointmentMessageKey::appointmentId($key);

        return $appointmentId === null || Appointment::query()->find($appointmentId)?->standsAgreed() === true;
    }
}
