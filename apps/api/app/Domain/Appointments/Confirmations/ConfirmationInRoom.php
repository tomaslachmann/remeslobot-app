<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Support\Str;

/**
 * Jediná definice „potvrzení termínu v místnosti“ (#1615, review #1286 L5): potvrzení po souhlasu řemeslníka od kódu
 * (`CustomerConfirmations`) i potvrzení z myšlení (`AppointmentConfirmedOffer`) se ptají tady, takže zákazník termín
 * nedostane potvrzený dvakrát, ať přijde první kterékoli. Potvrzení je odchozí zpráva šablony
 * {@see AppointmentConfirmedTemplate}, jejíž klíč nese ID termínu v obou tvarech ({@see AppointmentMessageKey::appointmentOf()}).
 *
 * Počítá se v jakémkoli stavu: čekající ve frontě odejde, odeslané zákazník má a vrácené nebo stažené řemeslník poslat
 * nechtěl, takže se znovu neposílá. Pojistka po Bářině zprávě (`CustomerConfirmations::afterUnheard()`) se tady neptá:
 * posílá potvrzení znovu právě proto, že to první zákazník neslyšel ({@see UnheardConfirmations}). Hledá se i ve
 * spojených místnostech ({@see RoomRedirect::merged()}). Čte ve firmě z kontextu volajícího.
 */
final class ConfirmationInRoom
{
    /** Je v místnosti `$roomId` (i spojené) potvrzení termínu `$appointmentId` v jakémkoli stavu? */
    public static function exists(string $roomId, string $appointmentId): bool
    {
        $keys = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('direction', MessageDirection::Outbound)
            ->where('template', AppointmentConfirmedTemplate::NAME)->pluck('idempotency_key');
        $id = Str::lower($appointmentId);

        return $keys->contains(fn (?string $key): bool => Str::lower((string) AppointmentMessageKey::appointmentOf((string) $key)) === $id);
    }
}
